<?php

declare(strict_types=1);

namespace Drupal\agency_personnel;

use Drupal\agency\Correction\CorrectionRefusal;
use Drupal\agency\Correction\CorrectionRequests;
use Drupal\agency\Evidence\MinimizedOutbox;
use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_personnel\Entity\Arrangement;
use Drupal\agency_personnel\Exception\ArrangementRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\user\UserInterface;

/**
 * The four arrangement actions: deny first, replay, revise, evidence.
 *
 * Every write is a new revision. No action classifies automatically, and
 * ending an arrangement changes no access and closes no obligation.
 */
final class ArrangementCommands {

  /**
   * Local grant for propose, amend and end.
   */
  public const COORDINATE = 'coordinate agency personnel arrangements';

  /**
   * Separate local grant for review.
   */
  public const REVIEW = 'review agency personnel arrangements';

  /**
   * Source kinds. Private evidence is only ever a File Gate reference.
   */
  private const SOURCE_KINDS = ['file_gate', 'agreement', 'correction', 'attested'];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
    private readonly MinimizedOutbox $outbox,
    private readonly TimeInterface $time,
    private readonly CorrectionRequests $corrections,
    private readonly ArrangementCorrectionTarget $target,
  ) {}

  /**
   * Proposes a draft arrangement with a source for each recorded fact.
   *
   * @param array<string, mixed> $input
   *   Requires person_uuid, kind, effective_from, owner_uid and sources.
   *   Optional effective_until, agreement_uuid and not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function propose(array $input, string $key): array {
    $this->assertRequest($input, $key, [
      'person_uuid', 'kind', 'effective_from', 'effective_until',
      'owner_uid', 'agreement_uuid', 'sources',
    ]);
    $person = $input['person_uuid'] ?? NULL;
    if (!is_string($person) || !Uuid::isValid($person)) {
      throw new ArrangementRefusal('invalid');
    }
    $facts = $this->facts($input);
    foreach (['kind', 'effective_from', 'owner_uid'] as $required) {
      if (!array_key_exists($required, $facts)) {
        throw new ArrangementRefusal('invalid');
      }
    }
    $sources = $this->sources($input['sources'] ?? NULL, array_keys($facts), NULL);
    $semantic = ['person_uuid' => $person, 'facts' => $facts, 'sources' => $sources];
    return $this->run('proposeArrangement', self::COORDINATE, '', $semantic, $key,
      function (UserInterface $account, string $actor) use ($person, $facts, $sources): array {
        $this->assertPerson($person);
        $this->assertFacts($facts);
        $this->assertDates($facts);
        $arrangement = $this->entities->getStorage('agency_arrangement')->create([
          'person_uuid' => $person,
          'status' => 'draft',
          'fact_sources' => $this->encode($sources),
        ] + $facts);
        if (!$arrangement instanceof Arrangement) {
          throw new ArrangementRefusal('failed');
        }
        return $this->save($arrangement, $account, $actor, 'proposeArrangement');
      });
  }

  /**
   * Amends facts as a new revision, optionally resolving a correction.
   *
   * @param array<string, mixed> $input
   *   Requires arrangement_uuid and revision_id. Changes and sources
   *   name the same facts. correction cites uuid, outcome and reason; a
   *   declined correction changes no fact and writes no revision.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function amend(array $input, string $key): array {
    $this->assertRequest($input, $key, [
      'arrangement_uuid', 'revision_id', 'changes', 'sources', 'correction',
    ]);
    [$uuid, $revision] = $this->target($input);
    $changes = $input['changes'] ?? [];
    if (!is_array($changes)) {
      throw new ArrangementRefusal('invalid');
    }
    $facts = $this->facts($changes, FALSE);
    $correction = $this->correction($input['correction'] ?? NULL);
    if ($correction !== NULL && $correction['outcome'] === 'declined') {
      if ($facts || !empty($input['sources'])) {
        throw new ArrangementRefusal('invalid');
      }
      $sources = [];
    }
    else {
      if (!$facts) {
        throw new ArrangementRefusal('invalid');
      }
      $sources = $this->sources($input['sources'] ?? NULL, array_keys($facts), $correction['uuid'] ?? NULL);
    }
    $semantic = [
      'revision_id' => $revision,
      'facts' => $facts,
      'sources' => $sources,
      'correction' => $correction,
    ];
    return $this->run('amendArrangement', self::COORDINATE, $uuid, $semantic, $key,
      function (UserInterface $account, string $actor) use ($uuid, $revision, $facts, $sources, $correction): array {
        // A pending correction on an ended arrangement can still be
        // declined so it closes. It is never applied.
        $declining = $correction !== NULL && $correction['outcome'] === 'declined';
        $arrangement = $this->lock($uuid, $revision, $declining ? ['draft', 'reviewed', 'ended'] : ['draft', 'reviewed']);
        if ($correction !== NULL) {
          $this->corrections->recordOutcome(
            $this->target,
            $correction['uuid'],
            $uuid,
            $correction['outcome'],
            $correction['reason'],
            $actor,
          );
        }
        if ($declining) {
          return $this->receipt($arrangement, $this->outbox->recordRequired(
            'agency_arrangement',
            $uuid,
            (int) $arrangement->getRevisionId(),
            'amendArrangement',
            $actor,
            (string) $arrangement->get('status')->value,
          ));
        }
        $this->assertFacts($facts);
        $this->assertDates($facts + $this->currentFacts($arrangement));
        foreach ($facts as $name => $value) {
          $arrangement->set($name, $value);
        }
        $arrangement->set('fact_sources', $this->encode($sources + $arrangement->factSources()));
        $arrangement->set('status', 'draft');
        $arrangement->set('classification_conclusion', NULL);
        $arrangement->set('classification_reviewer_uid', NULL);
        $arrangement->set('classification_reviewed_at', NULL);
        $arrangement->set('correction_uuid', $correction['uuid'] ?? NULL);
        return $this->save($arrangement, $account, $actor, 'amendArrangement');
      });
  }

  /**
   * Records a named reviewer's classification conclusion on one revision.
   *
   * @param array<string, mixed> $input
   *   Requires arrangement_uuid, revision_id and conclusion.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function review(array $input, string $key): array {
    $this->assertRequest($input, $key, ['arrangement_uuid', 'revision_id', 'conclusion']);
    [$uuid, $revision] = $this->target($input);
    $conclusion = $input['conclusion'] ?? NULL;
    if (!in_array($conclusion, Arrangement::KINDS, TRUE)) {
      throw new ArrangementRefusal('invalid');
    }
    $semantic = ['revision_id' => $revision, 'conclusion' => $conclusion];
    return $this->run('reviewArrangement', self::REVIEW, $uuid, $semantic, $key,
      function (UserInterface $account, string $actor) use ($uuid, $revision, $conclusion): array {
        $arrangement = $this->lock($uuid, $revision, ['draft']);
        if (in_array((int) $account->id(), $this->authorsSinceReview((int) $arrangement->id()), TRUE)) {
          throw new ArrangementRefusal('self_review_denied');
        }
        $arrangement->set('status', 'reviewed');
        $arrangement->set('classification_conclusion', $conclusion);
        $arrangement->set('classification_reviewer_uid', $account->id());
        $arrangement->set('classification_reviewed_at', $this->time->getCurrentTime());
        $arrangement->set('correction_uuid', NULL);
        return $this->save($arrangement, $account, $actor, 'reviewArrangement');
      });
  }

  /**
   * Records the end date and its source as a terminal revision.
   *
   * @param array<string, mixed> $input
   *   Requires arrangement_uuid, revision_id, effective_until and source.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function end(array $input, string $key): array {
    $this->assertRequest($input, $key, ['arrangement_uuid', 'revision_id', 'effective_until', 'source']);
    [$uuid, $revision] = $this->target($input);
    $facts = $this->facts(['effective_until' => $input['effective_until'] ?? NULL], FALSE);
    if (!isset($facts['effective_until'])) {
      throw new ArrangementRefusal('invalid');
    }
    $sources = $this->sources(['effective_until' => $input['source'] ?? NULL], ['effective_until'], NULL);
    $semantic = ['revision_id' => $revision, 'facts' => $facts, 'sources' => $sources];
    return $this->run('endArrangement', self::COORDINATE, $uuid, $semantic, $key,
      function (UserInterface $account, string $actor) use ($uuid, $revision, $facts, $sources): array {
        $arrangement = $this->lock($uuid, $revision, ['draft', 'reviewed']);
        $this->assertDates($facts + $this->currentFacts($arrangement));
        $arrangement->set('effective_until', $facts['effective_until']);
        $arrangement->set('fact_sources', $this->encode($sources + $arrangement->factSources()));
        $arrangement->set('status', 'ended');
        $arrangement->set('correction_uuid', NULL);
        return $this->save($arrangement, $account, $actor, 'endArrangement');
      });
  }

  /**
   * Authorizes, replays or writes once, and records evidence in one commit.
   *
   * @param string $action
   *   Ontology action id.
   * @param string $permission
   *   Required local grant.
   * @param string $target
   *   Arrangement UUID, or '' when proposing.
   * @param array<string, mixed> $semantic
   *   Canonical validated input.
   * @param string $key
   *   Idempotency key.
   * @param callable $write
   *   Writes and returns the receipt.
   *
   * @return array<string, mixed>
   *   Committed result.
   */
  private function run(string $action, string $permission, string $target, array $semantic, string $key, callable $write): array {
    $account = $this->authorize($permission);
    if (!$this->outbox->available()) {
      throw new ArrangementRefusal('unavailable');
    }
    $actor = hash('sha256', 'personnel:' . $account->id());
    $intent = hash('sha256', json_encode([$actor, $action, $target, $key], JSON_THROW_ON_ERROR));
    $hash = hash('sha256', json_encode($this->canonical($semantic), JSON_THROW_ON_ERROR));
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('agency_arrangement_intent', 'i')
        ->fields('i')
        ->condition('id', $intent)
        ->execute()
        ->fetchAssoc();
      if ($row) {
        if (!hash_equals($row['payload_hash'], $hash)) {
          throw new ArrangementRefusal('invalid');
        }
        $receipt = json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
        TransactionScope::commit($transaction);
        return ['outcome' => 'committed', 'receipt' => $receipt];
      }
      $receipt = $write($account, $actor);
      $this->database->insert('agency_arrangement_intent')->fields([
        'id' => $intent,
        'payload_hash' => $hash,
        'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
      ])->execute();
      TransactionScope::commit($transaction);
      return ['outcome' => 'committed', 'receipt' => $receipt];
    }
    catch (\Throwable $exception) {
      TransactionScope::rollBack($this->database, $transaction);
      $transaction = NULL;
      if ($exception instanceof ArrangementRefusal) {
        throw $exception;
      }
      if ($exception instanceof CorrectionRefusal) {
        throw new ArrangementRefusal($exception->reason);
      }
      throw new ArrangementRefusal('failed');
    }
  }

  /**
   * Requires an explicit grant on a fresh, active, non-anonymous account.
   */
  private function authorize(string $permission): UserInterface {
    $user = $this->entities->getStorage('user')->loadUnchanged($this->currentUser->id());
    if (!$user instanceof UserInterface || !$user->isActive() || $user->isAnonymous()
      || !$this->permissions->hasExplicitPermission($this->currentUser, $permission)
      || !$this->permissions->hasExplicitPermission($user, $permission)) {
      throw new ArrangementRefusal('forbidden');
    }
    return $user;
  }

  /**
   * Refuses tenant arguments, unknown fields, stale deadlines and bad keys.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   * @param string[] $allowed
   *   Accepted fields besides not_after.
   */
  private function assertRequest(array $input, string $key, array $allowed): void {
    if (array_key_exists('tenant', $input)) {
      throw new ArrangementRefusal('forbidden');
    }
    if (array_diff(array_keys($input), [...$allowed, 'not_after'])) {
      throw new ArrangementRefusal('invalid');
    }
    if (isset($input['not_after'])
      && (!is_int($input['not_after']) || $input['not_after'] <= $this->time->getCurrentTime())) {
      throw new ArrangementRefusal('timeout');
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key)) {
      throw new ArrangementRefusal('invalid');
    }
  }

  /**
   * Returns the arrangement UUID and the revision the caller acted on.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array{0: string, 1: int}
   *   UUID and expected revision id.
   */
  private function target(array $input): array {
    $uuid = $input['arrangement_uuid'] ?? NULL;
    $revision = $input['revision_id'] ?? NULL;
    if (!is_string($uuid) || !Uuid::isValid($uuid) || !is_int($revision) || $revision < 1) {
      throw new ArrangementRefusal('invalid');
    }
    return [$uuid, $revision];
  }

  /**
   * Shapes the fact values present in the payload.
   *
   * @param array<string, mixed> $input
   *   Payload holding facts.
   * @param bool $ignoreOthers
   *   Whether keys other than facts may be present.
   *
   * @return array<string, int|string>
   *   Facts keyed by name, in declared order.
   */
  private function facts(array $input, bool $ignoreOthers = TRUE): array {
    if (!$ignoreOthers && array_diff(array_keys($input), Arrangement::FACTS)) {
      throw new ArrangementRefusal('invalid');
    }
    $facts = [];
    foreach (Arrangement::FACTS as $name) {
      if (!array_key_exists($name, $input) || $input[$name] === NULL) {
        continue;
      }
      $value = $input[$name];
      $valid = match ($name) {
        'kind' => in_array($value, Arrangement::KINDS, TRUE),
        'effective_from', 'effective_until' => is_int($value) && $value > 0,
        'owner_uid' => is_int($value) && $value > 0,
        'agreement_uuid' => is_string($value) && Uuid::isValid($value),
      };
      if (!$valid) {
        throw new ArrangementRefusal('invalid');
      }
      $facts[$name] = $value;
    }
    return $facts;
  }

  /**
   * Requires exactly one well-formed source for each named fact.
   *
   * @param mixed $value
   *   Caller sources keyed by fact.
   * @param string[] $facts
   *   Facts that need a source.
   * @param string|null $correction
   *   The correction this amendment applies, if any.
   *
   * @return array<string, array{kind: string, reference?: string}>
   *   Sources keyed by fact.
   */
  private function sources(mixed $value, array $facts, ?string $correction): array {
    if (!is_array($value)) {
      throw new ArrangementRefusal('invalid');
    }
    $names = array_keys($value);
    sort($names);
    $expected = $facts;
    sort($expected);
    if ($names !== $expected) {
      throw new ArrangementRefusal('invalid');
    }
    $sources = [];
    foreach ($facts as $fact) {
      $source = $value[$fact];
      if (!is_array($source) || array_diff(array_keys($source), ['kind', 'reference'])
        || !in_array($source['kind'] ?? NULL, self::SOURCE_KINDS, TRUE)) {
        throw new ArrangementRefusal('invalid');
      }
      if ($source['kind'] === 'attested') {
        if (array_key_exists('reference', $source)) {
          throw new ArrangementRefusal('invalid');
        }
        $sources[$fact] = ['kind' => 'attested'];
        continue;
      }
      $reference = $source['reference'] ?? NULL;
      if (!is_string($reference) || !Uuid::isValid($reference)
        || ($source['kind'] === 'correction' && $reference !== $correction)) {
        throw new ArrangementRefusal('invalid');
      }
      $sources[$fact] = ['kind' => $source['kind'], 'reference' => $reference];
    }
    return $sources;
  }

  /**
   * Validates a cited correction outcome.
   *
   * @return array{uuid: string, outcome: string, reason: string}|null
   *   The cited correction, or NULL.
   */
  private function correction(mixed $value): ?array {
    if ($value === NULL) {
      return NULL;
    }
    if (!is_array($value) || array_diff(array_keys($value), ['uuid', 'outcome', 'reason'])
      || !is_string($value['uuid'] ?? NULL) || !Uuid::isValid($value['uuid'])
      || !in_array($value['outcome'] ?? NULL, ['applied', 'declined'], TRUE)
      || !is_string($value['reason'] ?? '')) {
      throw new ArrangementRefusal('invalid');
    }
    return [
      'uuid' => $value['uuid'],
      'outcome' => $value['outcome'],
      'reason' => $value['reason'] ?? '',
    ];
  }

  /**
   * Refuses an unknown person.
   */
  private function assertPerson(string $person): void {
    if (!$this->entities->getStorage('agency_person')->loadByProperties(['uuid' => $person])) {
      throw new ArrangementRefusal('invalid');
    }
  }

  /**
   * Refuses an inactive owner or an unknown agreement.
   *
   * @param array<string, int|string> $facts
   *   Facts being written.
   */
  private function assertFacts(array $facts): void {
    if (isset($facts['owner_uid'])) {
      $owner = $this->entities->getStorage('user')->loadUnchanged($facts['owner_uid']);
      if (!$owner instanceof UserInterface || !$owner->isActive() || $owner->isAnonymous()) {
        throw new ArrangementRefusal('invalid');
      }
    }
    if (isset($facts['agreement_uuid'])
      && !$this->entities->getStorage('agency_agreement')->loadByProperties(['uuid' => $facts['agreement_uuid']])) {
      throw new ArrangementRefusal('invalid');
    }
  }

  /**
   * Requires the end to follow the start.
   *
   * @param array<string, int|string> $facts
   *   Effective facts after the write.
   */
  private function assertDates(array $facts): void {
    if (isset($facts['effective_from'], $facts['effective_until'])
      && $facts['effective_until'] <= $facts['effective_from']) {
      throw new ArrangementRefusal('invalid');
    }
  }

  /**
   * Returns the stored date facts of the current revision.
   *
   * @return array<string, int>
   *   Date facts keyed by name.
   */
  private function currentFacts(Arrangement $arrangement): array {
    $facts = [];
    foreach (['effective_from', 'effective_until'] as $name) {
      $value = $arrangement->get($name)->value;
      if ($value !== NULL && $value !== '') {
        $facts[$name] = (int) $value;
      }
    }
    return $facts;
  }

  /**
   * Locks the arrangement row and refuses stale or terminal input.
   *
   * @param string $uuid
   *   Arrangement UUID.
   * @param int $revision
   *   The revision the caller acted on.
   * @param string[] $from
   *   States this action may leave.
   */
  private function lock(string $uuid, int $revision, array $from): Arrangement {
    $query = $this->database->select('agency_arrangement', 'a')
      ->fields('a', ['id', 'revision_id'])
      ->condition('uuid', $uuid);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new ArrangementRefusal('not_found');
    }
    $arrangement = $this->entities->getStorage('agency_arrangement')->loadUnchanged($row['id']);
    if (!$arrangement instanceof Arrangement) {
      throw new ArrangementRefusal('not_found');
    }
    if (!in_array($arrangement->get('status')->value, $from, TRUE)) {
      throw new ArrangementRefusal('invalid_state');
    }
    if ((int) $row['revision_id'] !== $revision) {
      throw new ArrangementRefusal('stale');
    }
    return $arrangement;
  }

  /**
   * Returns everyone who may not review the current revision.
   *
   * That is the proposer, and the author of every revision after the most
   * recent review. Before the first review, every author since the
   * proposal.
   *
   * @return int[]
   *   User ids.
   */
  private function authorsSinceReview(int $id): array {
    $last = $this->database->select('agency_arrangement_revision', 'r')
      ->condition('id', $id)
      ->condition('status', 'reviewed');
    $last->addExpression('MAX(revision_id)');
    $since = (int) $last->execute()->fetchField();
    $authors = $this->database->select('agency_arrangement_revision', 'r')
      ->fields('r', ['revision_user'])
      ->condition('id', $id)
      ->condition('revision_id', $since, '>')
      ->execute()
      ->fetchCol();
    $proposer = $this->database->select('agency_arrangement_revision', 'r')
      ->fields('r', ['revision_user'])
      ->condition('id', $id)
      ->orderBy('revision_id')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return array_map('intval', [...$authors, $proposer]);
  }

  /**
   * Saves a new revision and records its evidence.
   */
  private function save(Arrangement $arrangement, UserInterface $account, string $actor, string $action): array {
    if (!$arrangement->isNew()) {
      $arrangement->setNewRevision(TRUE);
    }
    $arrangement->setRevisionUserId((int) $account->id());
    $arrangement->setRevisionCreationTime($this->time->getCurrentTime());
    $arrangement->save();
    return $this->receipt($arrangement, $this->outbox->recordRequired(
      'agency_arrangement',
      (string) $arrangement->uuid(),
      (int) $arrangement->getRevisionId(),
      $action,
      $actor,
      (string) $arrangement->get('status')->value,
    ));
  }

  /**
   * Builds the minimal receipt.
   *
   * @return array<string, mixed>
   *   Receipt.
   */
  private function receipt(Arrangement $arrangement, string $event): array {
    return [
      'id' => $event,
      'arrangement_id' => $arrangement->uuid(),
      'revision_id' => (int) $arrangement->getRevisionId(),
      'effective_at' => $this->time->getCurrentTime(),
      'state' => $arrangement->get('status')->value,
    ];
  }

  /**
   * Encodes sources in a stable order.
   *
   * @param array<string, array{kind: string, reference?: string}> $sources
   *   Sources keyed by fact.
   */
  private function encode(array $sources): string {
    ksort($sources);
    return json_encode($sources, JSON_THROW_ON_ERROR);
  }

  /**
   * Recursively key-sorts input for the replay fingerprint.
   *
   * @param array<mixed> $value
   *   Semantic input.
   *
   * @return array<mixed>
   *   Sorted input.
   */
  private function canonical(array $value): array {
    ksort($value);
    foreach ($value as $name => $item) {
      if (is_array($item)) {
        $value[$name] = $this->canonical($item);
      }
    }
    return $value;
  }

}
