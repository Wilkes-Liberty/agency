<?php

declare(strict_types=1);

namespace Drupal\agency_roster;

use Drupal\agency_roster\Entity\RosterParticipation;
use Drupal\agency_roster\Exception\RosterRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\user\UserInterface;

/**
 * Named roster actions: joinRoster, pause, resume and departRoster.
 *
 * Each action denies first, checks the explicit coordinator grant,
 * evaluates its criteria, appends one participation revision and queues
 * minimized evidence in the same transaction. No action changes access,
 * entitlements, assignments or other open obligations.
 */
final class RosterActions {

  /**
   * Transition actions: the states each may start from, and its target.
   */
  private const TRANSITIONS = [
    'pauseParticipation' => [['active'], 'paused'],
    'resumeParticipation' => [['paused'], 'active'],
    'departRoster' => [['active', 'paused'], 'departed'],
  ];

  /**
   * Longest accepted transition reason, in characters.
   */
  private const REASON_LENGTH = 1024;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly RosterAuthority $authority,
    private readonly RosterOutbox $outbox,
    private readonly TimeInterface $time,
    private readonly TransactionCommitter $committer,
  ) {}

  /**
   * Starts an active participation for a person with an approved relationship.
   *
   * The evidence for the criterion is a Discovery relationship for the
   * person that moved forward and whose entitlement is still active. The
   * ontology also accepts a current personnel arrangement; Arrangement is
   * not implemented, so that alternative cannot satisfy the criterion yet.
   *
   * @param array<string, mixed> $input
   *   Requires person_uuid, owner_uid, effective_from and reason. Optional
   *   reason_code (a term id) and not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function joinRoster(array $input, string $key): array {
    return $this->execute('joinRoster', $input, $key);
  }

  /**
   * Pauses an active participation. Access and entitlements are unchanged.
   *
   * @param array<string, mixed> $input
   *   Requires participation_uuid, revision_id, effective_at and reason.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function pauseParticipation(array $input, string $key): array {
    return $this->execute('pauseParticipation', $input, $key);
  }

  /**
   * Resumes a paused participation. Access and entitlements are unchanged.
   *
   * @param array<string, mixed> $input
   *   Requires participation_uuid, revision_id, effective_at and reason.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function resumeParticipation(array $input, string $key): array {
    return $this->execute('resumeParticipation', $input, $key);
  }

  /**
   * Ends a participation and queues the personnel offboarding handoff.
   *
   * Departure is terminal. It records an offboarding intent only; it does
   * not offboard, revoke access or close time, expenses or assignments.
   *
   * @param array<string, mixed> $input
   *   Requires participation_uuid, revision_id, effective_at and reason.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function departRoster(array $input, string $key): array {
    return $this->execute('departRoster', $input, $key);
  }

  /**
   * Runs one action in one root transaction.
   *
   * @param string $operation
   *   Ontology action id.
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  private function execute(string $operation, array $input, string $key): array {
    $this->assertRequest($operation, $input, $key);
    $account = $this->authority->coordinator();
    $actor = hash('sha256', 'coordinator:' . $account->id());
    $semantic = $this->semantic($operation, $input);
    $context = $semantic['participation_uuid'] ?? $semantic['person_uuid'];
    $intent = hash('sha256', json_encode(
      [$actor, $operation, $context, $key],
      JSON_THROW_ON_ERROR,
    ));
    $hash = $this->fingerprint($semantic);
    if ($this->database->inTransaction()) {
      throw new RosterRefusal('failed');
    }
    $transaction = $this->database->startTransaction();
    try {
      $replay = $this->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->committer->commit($transaction);
        unset($transaction);
        return ['outcome' => 'committed', 'receipt' => $replay];
      }
      $participation = $operation === 'joinRoster'
        ? $this->join($semantic, $account)
        : $this->transition($operation, $semantic, $account);
      $revision = (int) $participation->getRevisionId();
      $effective = (int) $participation->get('effective_from')->value;
      $event = $this->outbox->recordRequired(
        $operation,
        (string) $participation->uuid(),
        $revision,
        $actor,
        $effective,
      );
      if ($operation === 'departRoster') {
        $this->outbox->recordRequired(
          'offboardingHandoff',
          (string) $participation->uuid(),
          $revision,
          $actor,
          $effective,
        );
      }
      $receipt = [
        'id' => $event,
        'participation_id' => $participation->uuid(),
        'revision_id' => $revision,
        'state' => $participation->get('status')->value,
        'effective_at' => $effective,
      ];
      $this->database->insert('agency_roster_intent')->fields([
        'id' => $intent,
        'payload_hash' => $hash,
        'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
      ])->execute();
      $this->committer->commit($transaction);
      unset($transaction);
      return ['outcome' => 'committed', 'receipt' => $receipt];
    }
    catch (\Throwable $exception) {
      try {
        $transaction?->rollBack();
      }
      finally {
        unset($transaction);
      }
      $this->entities->getStorage('agency_roster_participation')
        ->resetCache();
      if ($exception instanceof RosterRefusal) {
        throw $exception;
      }
      if ($exception instanceof IntegrityConstraintViolationException) {
        throw new RosterRefusal('collision');
      }
      throw new RosterRefusal('failed');
    }
  }

  /**
   * Refuses tenant arguments, unknown fields, stale deadlines and bad keys.
   *
   * @param string $operation
   *   Ontology action id.
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   */
  private function assertRequest(
    string $operation,
    array $input,
    string $key,
  ): void {
    if (array_key_exists('tenant', $input)) {
      throw new RosterRefusal('forbidden');
    }
    $allowed = $operation === 'joinRoster'
      ? ['person_uuid', 'owner_uid', 'effective_from', 'reason', 'reason_code', 'not_after']
      : ['participation_uuid', 'revision_id', 'effective_at', 'reason', 'reason_code', 'not_after'];
    foreach (array_keys($input) as $field) {
      if (!in_array($field, $allowed, TRUE)) {
        throw new RosterRefusal('invalid');
      }
    }
    if (isset($input['not_after'])) {
      if (!is_int($input['not_after'])
        || $input['not_after'] <= $this->time->getCurrentTime()) {
        throw new RosterRefusal('timeout');
      }
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key)) {
      throw new RosterRefusal('invalid');
    }
  }

  /**
   * Returns the canonical write input after validation.
   *
   * @param string $operation
   *   Ontology action id.
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array<string, int|string>
   *   Canonical write input.
   */
  private function semantic(string $operation, array $input): array {
    $semantic = ['reason' => $this->reason($input['reason'] ?? NULL)];
    if (array_key_exists('reason_code', $input)) {
      $semantic['reason_code'] = $this->reasonCode($input['reason_code']);
    }
    if ($operation === 'joinRoster') {
      $semantic['person_uuid'] = $this->uuid($input['person_uuid'] ?? NULL);
      $semantic['owner_uid'] = $this->positive($input['owner_uid'] ?? NULL);
      $semantic['effective_from'] = $this->positive(
        $input['effective_from'] ?? NULL,
      );
      return $semantic;
    }
    $semantic['participation_uuid'] = $this->uuid(
      $input['participation_uuid'] ?? NULL,
    );
    $semantic['revision_id'] = $this->positive($input['revision_id'] ?? NULL);
    $semantic['effective_at'] = $this->positive($input['effective_at'] ?? NULL);
    return $semantic;
  }

  /**
   * Validates a required UUID.
   */
  private function uuid(mixed $value): string {
    if (!is_string($value) || !Uuid::isValid($value)) {
      throw new RosterRefusal('invalid');
    }
    return strtolower($value);
  }

  /**
   * Validates a required positive integer.
   */
  private function positive(mixed $value): int {
    if (!is_int($value) || $value < 1) {
      throw new RosterRefusal('invalid');
    }
    return $value;
  }

  /**
   * Validates a required, bounded transition reason.
   */
  private function reason(mixed $value): string {
    if (!is_string($value)) {
      throw new RosterRefusal('invalid');
    }
    $reason = trim($value);
    if ($reason === '' || mb_strlen($reason) > self::REASON_LENGTH) {
      throw new RosterRefusal('invalid');
    }
    return $reason;
  }

  /**
   * Validates an optional reason code: a term in the roster reason vocabulary.
   */
  private function reasonCode(mixed $value): int {
    $tid = $this->positive($value);
    $term = $this->entities->getStorage('taxonomy_term')->load($tid);
    if (!$term instanceof TermInterface
      || $term->bundle() !== RosterParticipation::REASON_VOCABULARY) {
      throw new RosterRefusal('invalid');
    }
    return $tid;
  }

  /**
   * Replays a matching receipt, or refuses a drifted payload.
   *
   * The caller has already passed the current authority check.
   *
   * @param string $intent
   *   Intent row id.
   * @param string $hash
   *   Payload fingerprint.
   *
   * @return array<string, mixed>|null
   *   Stored receipt, or NULL when this is a new intent.
   */
  private function replay(string $intent, string $hash): ?array {
    $row = $this->database->select('agency_roster_intent', 'i')
      ->fields('i')
      ->condition('id', $intent)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!hash_equals($row['payload_hash'], $hash)) {
      throw new RosterRefusal('invalid');
    }
    $receipt = json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
    $found = (int) $this->entities->getStorage('agency_roster_participation')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $receipt['participation_id'])
      ->count()
      ->execute();
    if ($found !== 1) {
      throw new RosterRefusal('not_found');
    }
    return $receipt;
  }

  /**
   * Creates an active participation after the submission criterion holds.
   *
   * @param array<string, int|string> $semantic
   *   Canonical write input.
   * @param \Drupal\user\UserInterface $account
   *   Fresh coordinator.
   *
   * @return \Drupal\agency_roster\Entity\RosterParticipation
   *   The saved participation.
   */
  private function join(
    array $semantic,
    UserInterface $account,
  ): RosterParticipation {
    $person = (string) $semantic['person_uuid'];
    $people = (int) $this->entities->getStorage('agency_person')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $person)
      ->count()
      ->execute();
    if ($people !== 1) {
      throw new RosterRefusal('not_found');
    }
    $owner = $this->entities->getStorage('user')
      ->loadUnchanged($semantic['owner_uid']);
    if (!$owner instanceof UserInterface || !$owner->isActive()
      || $owner->isAnonymous()) {
      throw new RosterRefusal('invalid');
    }
    if (!$this->approvedRelationship($person)) {
      throw new RosterRefusal(RosterRefusal::NO_APPROVED_RELATIONSHIP);
    }
    $open = $this->database->select('agency_roster_open', 'o')
      ->fields('o', ['participation_uuid'])
      ->condition('person_uuid', $person)
      ->execute()
      ->fetchField();
    if ($open !== FALSE) {
      throw new RosterRefusal('collision');
    }
    $participation = $this->entities->getStorage('agency_roster_participation')
      ->create([
        'person_uuid' => $person,
        'owner_uid' => $owner->id(),
        'effective_from' => $semantic['effective_from'],
        'effective_until' => NULL,
        'status' => 'active',
        'revision_user' => $account->id(),
        'revision_created' => $this->time->getCurrentTime(),
        'revision_log_message' => $semantic['reason'],
        'reason_code' => $semantic['reason_code'] ?? NULL,
      ]);
    if (!$participation instanceof RosterParticipation) {
      throw new RosterRefusal('failed');
    }
    $this->database->insert('agency_roster_open')->fields([
      'person_uuid' => $person,
      'participation_uuid' => $participation->uuid(),
    ])->execute();
    $participation->save();
    return $participation;
  }

  /**
   * Whether Discovery records show an approved relationship for a person.
   *
   * Approved means the participant accepted a moveForward proposal
   * (state moved_forward) and the relationship's entitlement is active,
   * not suspended or revoked. Reading these records changes nothing.
   */
  private function approvedRelationship(string $person): bool {
    $relationships = $this->entities->getStorage('agency_discovery')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('person_uuid', $person)
      ->condition('state', 'moved_forward')
      ->execute();
    if (!$relationships) {
      return FALSE;
    }
    $uuids = [];
    foreach ($this->entities->getStorage('agency_discovery')
      ->loadMultiple($relationships) as $relationship) {
      $uuids[] = (string) $relationship->uuid();
    }
    $active = (int) $this->entities->getStorage('agency_entitlement')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('relationship_uuid', $uuids, 'IN')
      ->condition('status', 'active')
      ->count()
      ->execute();
    return $active > 0;
  }

  /**
   * Appends one transition revision to a locked, current participation.
   *
   * @param string $operation
   *   Transition action id.
   * @param array<string, int|string> $semantic
   *   Canonical write input.
   * @param \Drupal\user\UserInterface $account
   *   Fresh coordinator.
   *
   * @return \Drupal\agency_roster\Entity\RosterParticipation
   *   The saved participation.
   */
  private function transition(
    string $operation,
    array $semantic,
    UserInterface $account,
  ): RosterParticipation {
    $lock = $this->database->select('agency_roster_participation', 'p')
      ->fields('p', ['id', 'revision_id'])
      ->condition('uuid', $semantic['participation_uuid']);
    $lock->forUpdate();
    $row = $lock->execute()->fetchAssoc();
    if (!$row) {
      throw new RosterRefusal('not_found');
    }
    if ((int) $row['revision_id'] !== $semantic['revision_id']) {
      throw new RosterRefusal('stale');
    }
    $storage = $this->entities->getStorage('agency_roster_participation');
    $participation = $storage->loadUnchanged($row['id']);
    if (!$participation instanceof RosterParticipation) {
      throw new RosterRefusal('not_found');
    }
    [$from, $to] = self::TRANSITIONS[$operation];
    if (!in_array($participation->get('status')->value, $from, TRUE)) {
      throw new RosterRefusal('invalid_state');
    }
    $effective = (int) $semantic['effective_at'];
    if ($effective < (int) $participation->get('effective_from')->value) {
      throw new RosterRefusal('invalid');
    }
    $participation->set('status', $to);
    $participation->set('effective_from', $effective);
    if ($to === 'departed') {
      $participation->set('effective_until', $effective);
      $this->database->delete('agency_roster_open')
        ->condition('person_uuid', $participation->get('person_uuid')->value)
        ->condition('participation_uuid', $participation->uuid())
        ->execute();
    }
    $participation->setNewRevision(TRUE);
    $participation->set('revision_user', $account->id());
    $participation->set('revision_created', $this->time->getCurrentTime());
    $participation->set('revision_log_message', $semantic['reason']);
    $participation->set('reason_code', $semantic['reason_code'] ?? NULL);
    $participation->save();
    return $participation;
  }

  /**
   * Hashes the semantic payload for replay comparison.
   *
   * @param array<string, int|string> $semantic
   *   Canonical write input.
   *
   * @return string
   *   Hex SHA-256 digest.
   */
  private function fingerprint(array $semantic): string {
    ksort($semantic);
    return hash('sha256', json_encode($semantic, JSON_THROW_ON_ERROR));
  }

}
