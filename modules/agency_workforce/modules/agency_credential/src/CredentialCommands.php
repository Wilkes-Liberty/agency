<?php

declare(strict_types=1);

namespace Drupal\agency_credential;

use Drupal\agency_credential\Entity\Credential;
use Drupal\agency_credential\Entity\CredentialVerification;
use Drupal\agency_credential\Exception\CredentialRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\taxonomy\TermInterface;
use Drupal\user\UserInterface;

/**
 * The credential actions: deny paths, criteria, replay and evidence first.
 *
 * Each action checks authority, validates input, evaluates its submission
 * criteria, writes one domain change and its minimized evidence in one
 * transaction, and records an idempotency receipt. Verification is not
 * readiness and grants no access.
 */
final class CredentialCommands {

  /**
   * Local permission for verifyCredential and rejectCredential.
   */
  public const VERIFY = 'verify agency credentials';

  /**
   * Local maintenance permission for expireCredential.
   */
  public const EXPIRE = 'expire agency credentials';

  /**
   * Vocabulary that holds the credential kinds a site accepts.
   */
  public const KIND_VOCABULARY = 'agency_credential_kind';

  /**
   * Kind term flag: claims take an authoritative reference only.
   */
  public const AUTHORITATIVE_ONLY = 'agency_authoritative_only';

  /**
   * Claim revisions each action may write, as from and to states.
   *
   * These mirror the ontology transitions. A new claim always starts
   * submitted; renewal leaves an expired predecessor unchanged.
   */
  private const TRANSITIONS = [
    'renewCredential' => [['submitted', 'superseded']],
    'expireCredential' => [['submitted', 'expired']],
  ];

  /**
   * Claim fields a submitter or renewer may supply.
   */
  private const CLAIM_INPUT = [
    'issuer',
    'scope',
    'valid_from',
    'valid_until',
    'evidence_reference',
    'evidence_digest',
    'authoritative_reference',
    'not_after',
  ];

  /**
   * Decision fields a verifier may supply.
   */
  private const DECISION_INPUT = [
    'evidence_digest',
    'source',
    'scope',
    'effective_at',
    'not_after',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
    private readonly CredentialPrincipalInterface $principal,
    private readonly CredentialOutbox $outbox,
    private readonly TimeInterface $time,
    private readonly TransactionCommitter $committer,
  ) {}

  /**
   * Records a new claim for the caller's own person record.
   *
   * @param array<string, mixed> $input
   *   Requires person_uuid, kind (a credential kind term id), issuer,
   *   scope, valid_from and evidence_digest, with exactly one of
   *   evidence_reference (a File Gate object UUID) or
   *   authoritative_reference. valid_until and not_after are optional.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function submitCredential(array $input, string $key): array {
    $this->assertRequest($input, [...self::CLAIM_INPUT, 'person_uuid', 'kind'], $key);
    [$account, $person] = $this->entitledPrincipal();
    if (!isset($input['person_uuid']) || !is_string($input['person_uuid'])
      || !Uuid::isValid($input['person_uuid'])) {
      throw new CredentialRefusal('invalid');
    }
    if ($input['person_uuid'] !== $person) {
      throw new CredentialRefusal('forbidden');
    }
    $claim = $this->claimInput($input) + [
      'person_uuid' => $person,
      'kind' => $this->kind($input['kind'] ?? NULL),
    ];
    $this->assertEvidenceForm($claim['kind'], $claim);
    return $this->run('submitCredential', $account, '', $key, $claim,
      function () use ($claim, $account): array {
        $head = $this->headId($claim['person_uuid'], $claim['kind']);
        if ($this->head($head) !== NULL) {
          throw new CredentialRefusal('conflict');
        }
        $new = $this->newClaim($claim, $account, '');
        $this->database->insert('agency_credential_head')->fields([
          'id' => $head,
          'credential_uuid' => $new->uuid(),
          'version' => 1,
        ])->execute();
        $new->save();
        return [$this->claimEvent('submitCredential', $new, $account)];
      });
  }

  /**
   * Records a new claim that supersedes the caller's current claim.
   *
   * A submitted claim becomes superseded in a new revision. An expired
   * claim stays expired. Both remain readable history.
   *
   * @param string $credentialId
   *   UUID of the claim being renewed.
   * @param array<string, mixed> $input
   *   Claim fields as for submitCredential, without person_uuid and kind.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt naming the new claim.
   */
  public function renewCredential(
    string $credentialId,
    array $input,
    string $key,
  ): array {
    $this->assertRequest($input, self::CLAIM_INPUT, $key, $credentialId);
    [$account, $person] = $this->entitledPrincipal();
    $claim = $this->claimInput($input);
    return $this->run('renewCredential', $account, $credentialId, $key, $claim,
      function () use ($credentialId, $claim, $account, $person): array {
        $old = $this->loadClaim($credentialId);
        if ($old->scalar('person_uuid') !== $person) {
          throw new CredentialRefusal('not_found');
        }
        if ($old->scalar('status') === 'superseded') {
          throw new CredentialRefusal('conflict');
        }
        $this->assertEvidenceForm($old->integer('kind'), $claim);
        $new = $this->newClaim($claim + [
          'person_uuid' => $person,
          'kind' => $old->integer('kind'),
        ], $account, $old->uuid());
        $this->advanceHead($old, $new->uuid());
        $new->save();
        $events = [$this->claimEvent('renewCredential', $new, $account)];
        if ($old->scalar('status') === 'submitted') {
          $this->revise($old, 'renewCredential', 'superseded', $account);
          $events[] = $this->claimEvent('renewCredential', $old, $account);
        }
        return $events;
      });
  }

  /**
   * Appends a verified decision on the current claim evidence.
   *
   * @param string $credentialId
   *   UUID of the claim ruled on.
   * @param array<string, mixed> $input
   *   Requires evidence_digest, source and scope. effective_at and
   *   not_after are optional.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function verifyCredential(
    string $credentialId,
    array $input,
    string $key,
  ): array {
    return $this->decide('verifyCredential', 'verified', $credentialId, $input, $key);
  }

  /**
   * Appends a rejected decision on the current claim evidence.
   *
   * @param string $credentialId
   *   UUID of the claim ruled on.
   * @param array<string, mixed> $input
   *   As for verifyCredential.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function rejectCredential(
    string $credentialId,
    array $input,
    string $key,
  ): array {
    return $this->decide('rejectCredential', 'rejected', $credentialId, $input, $key);
  }

  /**
   * Records that a submitted claim's validity window has ended.
   *
   * Expiry is a new revision. Earlier revisions and decisions remain.
   *
   * @param string $credentialId
   *   UUID of the claim.
   * @param array<string, mixed> $input
   *   Optional not_after.
   * @param string $key
   *   One maintenance idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function expireCredential(
    string $credentialId,
    array $input,
    string $key,
  ): array {
    $this->assertRequest($input, ['not_after'], $key, $credentialId);
    $account = $this->granted(self::EXPIRE);
    return $this->run('expireCredential', $account, $credentialId, $key, [],
      function () use ($credentialId, $account): array {
        $claim = $this->loadClaim($credentialId);
        $until = $claim->integer('valid_until');
        if ($claim->scalar('status') !== 'submitted' || $until < 1
          || $until > $this->time->getCurrentTime()) {
          throw new CredentialRefusal('conflict');
        }
        $this->advanceHead($claim, $claim->uuid());
        $this->revise($claim, 'expireCredential', 'expired', $account);
        return [$this->claimEvent('expireCredential', $claim, $account)];
      });
  }

  /**
   * Shared verify and reject path.
   *
   * @param string $operation
   *   The verifyCredential or rejectCredential action id.
   * @param string $decision
   *   The verified or rejected decision.
   * @param string $credentialId
   *   UUID of the claim ruled on.
   * @param array<string, mixed> $input
   *   Decision input.
   * @param string $key
   *   Idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  private function decide(
    string $operation,
    string $decision,
    string $credentialId,
    array $input,
    string $key,
  ): array {
    $this->assertRequest($input, self::DECISION_INPUT, $key, $credentialId);
    $account = $this->granted(self::VERIFY);
    $ruling = $this->decisionInput($input);
    return $this->run($operation, $account, $credentialId, $key, $ruling,
      function () use ($operation, $decision, $credentialId, $ruling, $account): array {
        $claim = $this->loadClaim($credentialId);
        if ($claim->scalar('status') === 'superseded') {
          throw new CredentialRefusal('evidence_digest_stale');
        }
        $until = $claim->integer('valid_until');
        if ($claim->scalar('status') !== 'submitted'
          || ($until > 0 && $until <= $this->time->getCurrentTime())) {
          throw new CredentialRefusal('conflict');
        }
        // Criterion verifier_is_not_submitter.
        if ($claim->integer('owner_uid') === (int) $account->id()
          || $this->principal->personFor($account) === $claim->scalar('person_uuid')) {
          throw new CredentialRefusal('self_verification_denied');
        }
        // Criterion evidence_digest_matches_current_claim.
        if (!hash_equals($claim->scalar('evidence_digest'), $ruling['evidence_digest'])) {
          throw new CredentialRefusal('evidence_digest_stale');
        }
        $this->advanceHead($claim, $claim->uuid());
        $record = $this->entities->getStorage('agency_credential_verification')
          ->create([
            'credential_uuid' => $claim->uuid(),
            'decision' => $decision,
            'source' => $ruling['source'],
            'verifier_uid' => $account->id(),
            'scope' => $ruling['scope'],
            'evidence_digest' => $ruling['evidence_digest'],
            'effective_at' => $ruling['effective_at'] ?? $this->time->getCurrentTime(),
          ]);
        if (!$record instanceof CredentialVerification) {
          throw new CredentialRefusal('failed');
        }
        $record->save();
        $event = $this->outbox->recordRequired(
          $operation,
          'agency_credential_verification',
          (string) $record->uuid(),
          NULL,
          $this->actor($account),
          $decision,
        );
        return [
          [
            'event' => $event,
            'entity_type' => 'agency_credential_verification',
            'entity_id' => $record->uuid(),
            'revision_id' => NULL,
            'credential_id' => $claim->uuid(),
            'state' => $decision,
          ],
        ];
      });
  }

  /**
   * Runs one write inside a transaction with replay and receipt handling.
   *
   * @param string $operation
   *   Ontology action id.
   * @param \Drupal\user\UserInterface $account
   *   Fresh, authorized account.
   * @param string $context
   *   Target credential UUID, or empty for a first claim.
   * @param string $key
   *   Idempotency key.
   * @param array<string, mixed> $semantic
   *   Canonical input after authorization.
   * @param callable(): list<array<string, mixed>> $write
   *   Performs the domain write and returns its events, primary first.
   *
   * @return array<string, mixed>
   *   Committed outcome and receipt.
   */
  private function run(
    string $operation,
    UserInterface $account,
    string $context,
    string $key,
    array $semantic,
    callable $write,
  ): array {
    $intent = hash('sha256', json_encode(
      [$this->actor($account), $operation, $context, $key],
      JSON_THROW_ON_ERROR,
    ));
    $hash = $this->fingerprint($semantic);
    $transaction = $this->database->startTransaction();
    try {
      $replay = $this->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->committer->commit($transaction);
        unset($transaction);
        return ['outcome' => 'committed', 'receipt' => $replay];
      }
      $events = $write();
      $primary = $events[0];
      $receipt = [
        'id' => $primary['event'],
        'operation' => $operation,
        'entity_type' => $primary['entity_type'],
        'entity_id' => $primary['entity_id'],
        'revision_id' => $primary['revision_id'],
        'credential_id' => $primary['credential_id'],
        'state' => $primary['state'],
        'effective_at' => $this->time->getCurrentTime(),
      ];
      $this->database->insert('agency_credential_intent')->fields([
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
      if ($exception instanceof CredentialRefusal) {
        throw $exception;
      }
      if ($exception instanceof IntegrityConstraintViolationException) {
        throw new CredentialRefusal('conflict');
      }
      throw new CredentialRefusal('failed');
    }
  }

  /**
   * Refuses tenant arguments, unknown fields, stale deadlines and bad keys.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param list<string> $allowed
   *   Accepted input fields.
   * @param string $key
   *   Idempotency key.
   * @param string|null $credentialId
   *   Target claim UUID, when the action names one.
   */
  private function assertRequest(
    array $input,
    array $allowed,
    string $key,
    ?string $credentialId = NULL,
  ): void {
    if (array_key_exists('tenant', $input)) {
      throw new CredentialRefusal('forbidden');
    }
    foreach (array_keys($input) as $field) {
      if (!in_array($field, $allowed, TRUE)) {
        throw new CredentialRefusal('invalid');
      }
    }
    if (array_key_exists('not_after', $input)) {
      if (!is_int($input['not_after'])
        || $input['not_after'] <= $this->time->getCurrentTime()) {
        throw new CredentialRefusal('timeout');
      }
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key)) {
      throw new CredentialRefusal('invalid');
    }
    if ($credentialId !== NULL && !Uuid::isValid($credentialId)) {
      throw new CredentialRefusal('invalid');
    }
  }

  /**
   * Requires a fresh account bound to a person by the host principal port.
   *
   * @return array{0: \Drupal\user\UserInterface, 1: string}
   *   The account and the person UUID it may act for.
   */
  private function entitledPrincipal(): array {
    $user = $this->freshAccount();
    $person = $this->principal->personFor($user);
    if ($person === NULL || !Uuid::isValid($person)) {
      throw new CredentialRefusal('forbidden');
    }
    return [$user, $person];
  }

  /**
   * Requires an explicit, non-administrative grant on a fresh account.
   */
  private function granted(string $permission): UserInterface {
    $user = $this->freshAccount();
    if (!$this->permissions->hasExplicitPermission($this->currentUser, $permission)
      || !$this->permissions->hasExplicitPermission($user, $permission)) {
      throw new CredentialRefusal('forbidden');
    }
    return $user;
  }

  /**
   * Reloads the current account; anonymous and blocked accounts are refused.
   */
  private function freshAccount(): UserInterface {
    if ($this->currentUser->isAnonymous()) {
      throw new CredentialRefusal('forbidden');
    }
    $user = $this->entities->getStorage('user')
      ->loadUnchanged($this->currentUser->id());
    if (!$user instanceof UserInterface || !$user->isActive()
      || $user->isAnonymous()) {
      throw new CredentialRefusal('forbidden');
    }
    return $user;
  }

  /**
   * Validates claim fields shared by submit and renew.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array<string, string|int>
   *   Canonical claim fields.
   */
  private function claimInput(array $input): array {
    $from = $input['valid_from'] ?? NULL;
    $until = $input['valid_until'] ?? 0;
    if (!is_int($from) || $from < 1 || !is_int($until) || $until < 0
      || ($until > 0 && $until <= $from)
      || ($until > 0 && $until <= $this->time->getCurrentTime())) {
      throw new CredentialRefusal('invalid');
    }
    $reference = $input['evidence_reference'] ?? '';
    $authoritative = $input['authoritative_reference'] ?? '';
    if (!is_string($reference) || !is_string($authoritative)
      || ($reference === '') === ($authoritative === '')) {
      throw new CredentialRefusal('invalid');
    }
    if ($reference !== '' && (str_starts_with($reference, 'data:')
      || str_contains($reference, '://') || !Uuid::isValid($reference))) {
      throw new CredentialRefusal('invalid');
    }
    if ($authoritative !== ''
      && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,254}$/', $authoritative)) {
      throw new CredentialRefusal('invalid');
    }
    return [
      'issuer' => $this->text($input['issuer'] ?? NULL),
      'scope' => $this->text($input['scope'] ?? NULL),
      'valid_from' => $from,
      'valid_until' => $until,
      'evidence_reference' => $reference,
      'evidence_digest' => $this->digest($input['evidence_digest'] ?? NULL),
      'authoritative_reference' => $authoritative,
    ];
  }

  /**
   * Validates verifier input.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array<string, string|int>
   *   Canonical decision fields.
   */
  private function decisionInput(array $input): array {
    $ruling = [
      'evidence_digest' => $this->digest($input['evidence_digest'] ?? NULL),
      'source' => $this->text($input['source'] ?? NULL),
      'scope' => $this->text($input['scope'] ?? NULL),
    ];
    if (array_key_exists('effective_at', $input)) {
      $at = $input['effective_at'];
      if (!is_int($at) || $at < 1 || $at > $this->time->getCurrentTime()) {
        throw new CredentialRefusal('invalid');
      }
      $ruling['effective_at'] = $at;
    }
    return $ruling;
  }

  /**
   * Accepts a published term of the credential kind vocabulary.
   *
   * Kinds are site configuration: the package ships the vocabulary and no
   * terms.
   */
  private function kind(mixed $value): int {
    if (!is_int($value) || $value < 1) {
      throw new CredentialRefusal('invalid');
    }
    $term = $this->entities->getStorage('taxonomy_term')->load($value);
    if (!$term instanceof TermInterface || !$term->isPublished()
      || $term->bundle() !== self::KIND_VOCABULARY) {
      throw new CredentialRefusal('invalid');
    }
    return $value;
  }

  /**
   * Criterion kind_allows_evidence_form.
   *
   * A kind flagged authoritative-only refuses a File Gate evidence
   * reference; the claim must name the authoritative system's answer.
   *
   * @param int $kind
   *   Credential kind term id.
   * @param array<string, string|int> $claim
   *   Canonical claim fields.
   */
  private function assertEvidenceForm(int $kind, array $claim): void {
    if ($claim['evidence_reference'] === '') {
      return;
    }
    $term = $this->entities->getStorage('taxonomy_term')->load($kind);
    if ($term instanceof TermInterface
      && $term->hasField(self::AUTHORITATIVE_ONLY)
      && (bool) $term->get(self::AUTHORITATIVE_ONLY)->value) {
      throw new CredentialRefusal('authoritative_reference_required');
    }
  }

  /**
   * Accepts a single line of text up to 255 bytes.
   */
  private function text(mixed $value): string {
    if (!is_string($value) || $value === '' || strlen($value) > 255
      || trim($value) !== $value || preg_match('/[\x00-\x1F\x7F]/', $value)) {
      throw new CredentialRefusal('invalid');
    }
    return $value;
  }

  /**
   * Accepts a lowercase hex SHA-256 version digest.
   */
  private function digest(mixed $value): string {
    if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/', $value)) {
      throw new CredentialRefusal('invalid');
    }
    return $value;
  }

  /**
   * Creates an unsaved submitted claim.
   *
   * @param array<string, string|int> $claim
   *   Canonical claim fields with person_uuid and kind.
   * @param \Drupal\user\UserInterface $account
   *   Submitting account.
   * @param string $supersedes
   *   UUID of the superseded claim, or empty.
   */
  private function newClaim(
    array $claim,
    UserInterface $account,
    string $supersedes,
  ): Credential {
    $new = $this->entities->getStorage('agency_credential')->create($claim + [
      'supersedes_uuid' => $supersedes,
      'status' => 'submitted',
      'owner_uid' => $account->id(),
      'revision_created' => $this->time->getCurrentTime(),
      'revision_user' => $account->id(),
    ]);
    if (!$new instanceof Credential) {
      throw new CredentialRefusal('failed');
    }
    return $new;
  }

  /**
   * Saves a declared state change as a new claim revision.
   */
  private function revise(
    Credential $claim,
    string $operation,
    string $status,
    UserInterface $account,
  ): void {
    $step = [$claim->scalar('status'), $status];
    if (!in_array($step, self::TRANSITIONS[$operation] ?? [], TRUE)) {
      throw new CredentialRefusal('conflict');
    }
    $claim->setNewRevision(TRUE);
    $claim->set('status', $status);
    $claim->set('revision_created', $this->time->getCurrentTime());
    $claim->set('revision_user', $account->id());
    $claim->save();
  }

  /**
   * Loads a claim by UUID or refuses as not found.
   */
  private function loadClaim(string $uuid): Credential {
    $storage = $this->entities->getStorage('agency_credential');
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $claim = $loaded ? reset($loaded) : NULL;
    if (!$claim instanceof Credential) {
      throw new CredentialRefusal('not_found');
    }
    $fresh = $storage->loadUnchanged($claim->id());
    if (!$fresh instanceof Credential) {
      throw new CredentialRefusal('not_found');
    }
    return $fresh;
  }

  /**
   * Fence key for one person and credential kind.
   */
  private function headId(string $person, int $kind): string {
    return hash('sha256', json_encode([$person, $kind], JSON_THROW_ON_ERROR));
  }

  /**
   * Reads the fence row for a person and kind.
   *
   * @return array<string, mixed>|null
   *   The row, or NULL.
   */
  private function head(string $id): ?array {
    $row = $this->database->select('agency_credential_head', 'h')
      ->fields('h')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return $row ?: NULL;
  }

  /**
   * Moves the fence from a current claim; refuses when it is not current.
   *
   * The conditional update serializes writers on one person and kind and
   * refuses a writer whose claim was replaced after it was read.
   */
  private function advanceHead(Credential $current, string $next): void {
    $updated = $this->database->update('agency_credential_head')
      ->fields(['credential_uuid' => $next])
      ->expression('version', 'version + 1')
      ->condition('id', $this->headId(
        $current->scalar('person_uuid'),
        $current->integer('kind'),
      ))
      ->condition('credential_uuid', $current->uuid())
      ->execute();
    if ($updated !== 1) {
      throw new CredentialRefusal('conflict');
    }
  }

  /**
   * Records required evidence for a claim write.
   *
   * @return array<string, mixed>
   *   Event summary for the receipt.
   */
  private function claimEvent(
    string $operation,
    Credential $claim,
    UserInterface $account,
  ): array {
    $revision = (int) $claim->getRevisionId();
    $state = $claim->scalar('status');
    return [
      'event' => $this->outbox->recordRequired(
        $operation,
        'agency_credential',
        (string) $claim->uuid(),
        $revision,
        $this->actor($account),
        $state,
      ),
      'entity_type' => 'agency_credential',
      'entity_id' => $claim->uuid(),
      'revision_id' => $revision,
      'credential_id' => $claim->uuid(),
      'state' => $state,
    ];
  }

  /**
   * Returns a stored receipt, refuses drift, or NULL for a new intent.
   *
   * @return array<string, mixed>|null
   *   Stored receipt.
   */
  private function replay(string $intent, string $hash): ?array {
    $row = $this->database->select('agency_credential_intent', 'i')
      ->fields('i')
      ->condition('id', $intent)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!hash_equals($row['payload_hash'], $hash)) {
      throw new CredentialRefusal('invalid');
    }
    return json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
  }

  /**
   * Hashes the acting account for evidence and intent identity.
   */
  private function actor(UserInterface $account): string {
    return hash('sha256', 'account:' . $account->id());
  }

  /**
   * Hashes the canonical payload for replay comparison.
   *
   * @param array<string, mixed> $semantic
   *   Canonical input.
   */
  private function fingerprint(array $semantic): string {
    ksort($semantic);
    return hash('sha256', json_encode($semantic, JSON_THROW_ON_ERROR));
  }

}
