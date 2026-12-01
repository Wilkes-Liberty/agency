<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;

/**
 * Reprepares terminal client context without changing its verified principal.
 *
 * @internal
 */
final class ProfileReplacementJournal {

  /**
   * Constructs the journal over installed storage and current host facts.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared state and required evidence connection.
   * @param array $tables
   *   Request, grant, identity, generation, notification, history and outbox.
   * @param string $policy
   *   Current invitation policy identifier.
   * @param bool $simulation
   *   Fixed mode, checked independently by the host validation callback.
   * @param \Closure $authorize
   *   Rechecks inspect, prepare and manage authority; returns the actor ID.
   * @param \Closure $snapshot
   *   Loads and locks current client context for a Profile ID. Returns UID,
   *   Profile ID/UUID/revision and login email without altering account roles.
   * @param \Closure $validate
   *   Checks snapshot, old grant, identity and payload: old Profile absence,
   *   current mode, language and exact real authentication binding.
   *   Fact callbacks are read-only, effect-free and may run repeatedly.
   * @param \Closure $evidence
   *   Writes operation, request ID and metadata on the shared connection.
   * @param \Closure $clock
   *   Current positive epoch seconds.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly string $policy,
    private readonly bool $simulation,
    private readonly \Closure $authorize,
    private readonly \Closure $snapshot,
    private readonly \Closure $validate,
    private readonly \Closure $evidence,
    private readonly \Closure $clock,
  ) {
    $required = ['request', 'grant', 'identity', 'generation', 'notification', 'context_history', 'outbox'];
    if ($policy === '' || array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Invalid replacement storage mapping.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid replacement table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Replacement tables must be distinct.');
    }
  }

  /**
   * Returns a review digest over current stored context, never an access grant.
   */
  public function review(int $profileId): array {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Replacement review requires an owned root scope.');
    }
    $actor = $this->actor();
    // Discover outside the transaction; then lock request before host accounts.
    $snapshot = $this->currentSnapshot($profileId);
    $hints = $this->database->select($this->tables['grant'], 'g')->fields('g', ['request_id'])
      ->condition('uid', $snapshot['uid'])->range(0, 2)->execute()->fetchCol();
    if (count($hints) !== 1) {
      throw new \DomainException('One retained grant is required.');
    }
    return $this->transaction(function () use ($profileId, $actor, $hints): array {
      $this->row('request', $hints[0]);
      $facts = $this->facts($profileId, $hints[0]);
      $review = $this->reviewFacts($facts);
      $this->recheck($facts, $actor);
      return $review;
    });
  }

  /**
   * Archives original context and requires a fresh independent approval.
   */
  public function replace(string $id, int $revision, int $profileId, string $reviewDigest): void {
    $this->transaction(function () use ($id, $revision, $profileId, $reviewDigest): void {
      $actor = $this->actor();
      $request = $this->row('request', $id);
      if ((int) $request['revision'] !== $revision || !in_array($request['state'], ['approved', 'cancelled'], TRUE)) {
        throw new \DomainException('Stale request revision or invalid transition.');
      }
      $facts = $this->facts($profileId, $id);
      $review = $this->reviewFacts($facts);
      if ($facts['request'] !== $request || !hash_equals($review['digest'], $reviewDigest)) {
        throw new \DomainException('The retained identity or replacement Profile changed.');
      }
      $payload = [
        'uid' => $review['uid'],
        'profile_id' => $profileId,
        'profile_uuid' => $review['profile_uuid'],
        'profile_revision' => $review['profile_revision'],
        'login_email' => $review['login_email'],
        'destination' => $review['destination'],
        'package' => 'client_portal',
        'origin' => 'manual',
        'source_revision' => '',
        'locale' => $review['locale'],
        'template' => 'client-invitation-v1',
        'policy' => $this->policy,
      ];
      if (!$this->simulation) {
        $payload += ['issuer' => $review['issuer'], 'subject' => $review['subject']];
      }
      $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
      $digest = hash('sha256', $encoded);
      $created = ($this->clock)();
      if (!is_int($created) || $created < 1) {
        throw new \DomainException('Replacement time unavailable.');
      }
      $this->recheck($facts, $actor);
      (new PreparationReceipt($this->database, $this->tables['outbox']))
        ->preserveBeforeReplacement($request, $this->tables['context_history']);
      $historyId = bin2hex(random_bytes(16));
      $this->database->insert($this->tables['context_history'])->fields([
        'id' => $historyId,
        'request_id' => $id,
        'revision' => $revision + 1,
        'previous_request' => json_encode($request, JSON_THROW_ON_ERROR),
        'previous_grant' => json_encode($facts['grant'], JSON_THROW_ON_ERROR),
        'new_digest' => $digest,
        'profile_id' => $profileId,
        'profile_revision' => $review['profile_revision'],
        'actor' => $actor,
        'created' => $created,
      ])->execute();
      $history = $this->row('context_history', $historyId);
      $generations = $this->generations($id);
      $this->database->update($this->tables['generation'])->fields(['state' => 'revoked'])
        ->condition('request_id', $id)->condition('state', ['active', 'consumed'], 'IN')->execute();
      $grantChanges = ['profile_id' => $profileId, 'version' => (int) $facts['grant']['version'] + 1];
      $requestChanges = [
        'profile_id' => $profileId,
        'requester' => $actor,
        'digest' => $digest,
        'payload' => $encoded,
        'state' => 'submitted',
        'revision' => $revision + 1,
      ];
      $this->update('grant', $id, $grantChanges);
      $this->update('request', $id, $requestChanges);
      ($this->evidence)('access.context_reprepared', $id, [
        'revision_id' => $revision + 1,
        'entity_type' => 'profile',
        'external_id' => (int) $facts['grant']['profile_id'],
        'id' => $profileId,
      ]);
      $this->recheck($facts, $actor, $requestChanges, $grantChanges);
      $this->unchanged('context_history', $history);
      foreach ($generations as &$generation) {
        if (in_array($generation['state'], ['active', 'consumed'], TRUE)) {
          $generation['state'] = 'revoked';
        }
      }
      unset($generation);
      if ($this->generations($id) !== $generations) {
        throw new \DomainException('Invitation context changed during replacement.');
      }
    });
  }

  /**
   * Loads request-first locked records and explicit host Profile facts.
   */
  private function facts(int $profileId, string $expectedId): array {
    $snapshot = $this->currentSnapshot($profileId);
    $hints = $this->database->select($this->tables['grant'], 'g')->fields('g', ['request_id'])
      ->condition('uid', $snapshot['uid'])->range(0, 2)->execute()->fetchCol();
    if (count($hints) !== 1 || $hints[0] !== $expectedId) {
      throw new \DomainException('One retained grant is required.');
    }
    $request = $this->row('request', $hints[0]);
    $grant = $this->row('grant', $hints[0]);
    if ($grant['request_id'] !== $request['id'] || (int) $grant['uid'] !== $snapshot['uid']
      || !in_array($grant['state'], ['suspended', 'revoked'], TRUE) || $grant['audit_pending']
      || (int) $grant['profile_id'] === $profileId || (bool) $grant['simulation'] !== $this->simulation
      || !in_array($request['state'], ['approved', 'cancelled'], TRUE)
      || (int) $request['uid'] !== $snapshot['uid'] || (int) $request['profile_id'] !== (int) $grant['profile_id']) {
      throw new \DomainException('Only retained terminal context may be replaced.');
    }
    $query = $this->database->select($this->tables['identity'], 'i')->fields('i');
    $query->condition('uid', $snapshot['uid'])->range(0, 2)->forUpdate();
    $links = $query->execute()->fetchAll();
    $identity = $links ? (array) $links[0] : [];
    if (count($links) !== 1 || (int) $identity['verified'] !== 1
      || (bool) $identity['simulation'] !== $this->simulation
      || $identity['issuer'] === '' || $identity['subject'] === '') {
      throw new \DomainException('The original verified principal is required.');
    }
    $payload = json_decode($request['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || ($payload['package'] ?? '') !== 'client_portal'
      || ($payload['policy'] ?? '') !== $this->policy
      || !is_string($payload['destination'] ?? NULL) || !filter_var($payload['destination'], FILTER_VALIDATE_EMAIL)
      || !is_string($payload['locale'] ?? NULL)
      || ((isset($payload['issuer']) || isset($payload['subject']))
        && (($payload['issuer'] ?? NULL) !== $identity['issuer'] || ($payload['subject'] ?? NULL) !== $identity['subject']))) {
      throw new \DomainException('The retained invitation context is invalid.');
    }
    return compact('request', 'grant', 'snapshot', 'identity', 'payload');
  }

  /**
   * Recreates the established review shape and immutable context digest.
   */
  private function reviewFacts(array $facts): array {
    ['request' => $request, 'grant' => $grant, 'snapshot' => $snapshot, 'identity' => $identity, 'payload' => $payload] = $facts;
    $review = [
      'request_id' => $request['id'],
      'request_revision' => (int) $request['revision'],
      'grant_version' => (int) $grant['version'],
      'old_profile_id' => (int) $grant['profile_id'],
      'profile_id' => $snapshot['profile_id'],
      'profile_revision' => $snapshot['profile_revision'],
      'profile_uuid' => $snapshot['profile_uuid'],
      'uid' => $snapshot['uid'],
      'login_email' => $snapshot['login_email'],
      'destination' => $payload['destination'],
      'locale' => $payload['locale'],
      'issuer' => $identity['issuer'],
      'subject' => $identity['subject'],
    ];
    $review['digest'] = hash('sha256', json_encode([$review, $request, $grant, $identity], JSON_THROW_ON_ERROR));
    return $review;
  }

  /**
   * Refuses independent Profile/identity changes and callback state mutations.
   */
  private function recheck(array $facts, int $actor, array $requestChanges = [], array $grantChanges = []): void {
    $this->validateFacts($facts);
    $snapshot = $this->currentSnapshot($facts['snapshot']['profile_id']);
    if ($snapshot !== $facts['snapshot']) {
      throw new \DomainException('Replacement Profile changed.');
    }
    if ($this->actor() !== $actor) {
      throw new \DomainException('Replacement authority changed.');
    }
    $this->unchanged('request', $facts['request'], $requestChanges);
    $this->unchanged('grant', $facts['grant'], $grantChanges);
    $this->unchanged('identity', $facts['identity']);
    $this->noCompetingContext($facts['request']['id'], $snapshot['uid'], $snapshot['profile_id']);
  }

  /**
   * Copies all arguments before invoking potentially by-reference callbacks.
   */
  private function validateFacts(array $facts): void {
    ($this->validate)($facts['snapshot'], $facts['grant'], $facts['identity'], $facts['payload']);
  }

  /**
   * Current source callbacks must return explicit typed Profile identity.
   */
  private function currentSnapshot(int $profileId): array {
    $requested = $profileId;
    $snapshot = ($this->snapshot)($requested);
    if ($profileId < 1 || !is_array($snapshot) || ($snapshot['profile_id'] ?? NULL) !== $profileId
      || !is_int($snapshot['uid'] ?? NULL) || $snapshot['uid'] <= 1
      || !is_int($snapshot['profile_revision'] ?? NULL) || $snapshot['profile_revision'] < 1
      || !is_string($snapshot['profile_uuid'] ?? NULL) || $snapshot['profile_uuid'] === ''
      || !is_string($snapshot['login_email'] ?? NULL) || !filter_var($snapshot['login_email'], FILTER_VALIDATE_EMAIL)) {
      throw new \DomainException('A current Client Profile is required.');
    }
    return $snapshot;
  }

  /**
   * Unknown delivery and competing live preparations prevent context transfer.
   */
  private function noCompetingContext(string $id, int $uid, int $profileId): void {
    $query = $this->database->select($this->tables['request'], 'r');
    $query->condition($query->orConditionGroup()->condition('uid', $uid)->condition('profile_id', $profileId))
      ->condition('id', $id, '<>')->condition('state', ['needs_context', 'draft', 'submitted', 'approved'], 'IN');
    if ($query->countQuery()->execute()->fetchField()) {
      throw new \DomainException('Competing preparation must be resolved first.');
    }
    $query = $this->database->select($this->tables['generation'], 'g');
    $query->join($this->tables['notification'], 'n', 'n.generation_id = g.id');
    if ($query->condition('g.request_id', $id)->condition('n.state', 'unknown')->countQuery()->execute()->fetchField()) {
      throw new \DomainException('Unknown delivery must be reconciled first.');
    }
  }

  /**
   * Captures all generations under the request-owned lock.
   */
  private function generations(string $id): array {
    $query = $this->database->select($this->tables['generation'], 'g')->fields('g');
    $query->condition('request_id', $id)->orderBy('id')->forUpdate();
    return array_map(static fn(object $row): array => (array) $row, $query->execute()->fetchAll());
  }

  /**
   * Requires a positive current operator identity.
   */
  private function actor(): int {
    $actor = ($this->authorize)();
    if (!is_int($actor) || $actor < 1) {
      throw new \DomainException('Replacement authority unavailable.');
    }
    return $actor;
  }

  /**
   * Refuses changes without conflating database scalar types.
   */
  private function unchanged(string $table, array $original, array $changes = []): void {
    $expected = $original;
    foreach ($changes as $field => $value) {
      $expected[$field] = is_int($original[$field]) ? (int) $value : (string) $value;
    }
    if ($this->row($table, $original['id']) !== $expected) {
      throw new \DomainException('Replacement context changed.');
    }
  }

  /**
   * Owns its scope; caller snapshots cannot hide revocation or context changes.
   */
  private function transaction(\Closure $callback): mixed {
    if ($this->database->driver() === 'mysql') {
      if ($this->database->inTransaction()) {
        throw new \LogicException('Replacement requires an owned MySQL root.');
      }
      $this->database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $transaction = $this->database->startTransaction();
    try {
      if ($this->database->driver() === 'pgsql' && $this->database->query('SHOW transaction_isolation')->fetchField() !== 'read committed') {
        throw new \LogicException('Replacement requires READ COMMITTED.');
      }
      $result = $callback();
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Uses current locked storage rows.
   */
  private function row(string $table, string $id): array {
    $query = $this->database->select($this->tables[$table], 'r')->fields('r');
    $query->condition('id', $id)->forUpdate();
    return $query->execute()->fetchAssoc() ?: throw new \DomainException('Record unavailable.');
  }

  /**
   * Changes only journal-owned fields in the shared transaction.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->database->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
