<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;

/**
 * Commits fenced preparation and unknown delivery before external effects.
 *
 * This journal never provisions an identity, sends mail or activates access.
 * Each phase owns its root transaction. Hosts perform effects between phases.
 *
 * @internal
 */
final class DispatchJournal {

  /**
   * Constructs the journal over installed tables and effect-free host policy.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared state and required evidence connection.
   * @param array $tables
   *   Request, grant, operation, identity, generation and notification tables.
   * @param bool $simulation
   *   Fixed mode, separately authorized and gated by the host.
   * @param \Closure $validate
   *   Rechecks current approval, material context and recipient for a request.
   * @param \Closure $executor
   *   Returns the current nonnegative executor ID, without external effects.
   * @param \Closure $evidence
   *   Writes operation, request ID and metadata on the shared connection.
   * @param \Closure $clock
   *   Returns current positive epoch seconds.
   * @param \Drupal\agency_engagement\ClientAccess\NotificationJournal $notifications
   *   Receipt journal over the same connection and mapped records.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly bool $simulation,
    private readonly \Closure $validate,
    private readonly \Closure $executor,
    private readonly \Closure $evidence,
    private readonly \Closure $clock,
    private readonly NotificationJournal $notifications,
  ) {
    $required = ['request', 'grant', 'operation', 'identity', 'generation', 'notification'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Invalid dispatch storage mapping.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid dispatch table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Dispatch tables must be distinct.');
    }
  }

  /**
   * Reserves one worker fence; unknown outcomes require explicit recovery.
   */
  public function begin(string $id, ?int $recoveryRevision = NULL): array {
    return $this->transaction(function () use ($id, $recoveryRevision): array {
      [$request, $grant, $actor] = $this->context($id);
      $operation = $this->row('operation', $id);
      $payload = $this->payload($request);
      if (($payload['origin'] ?? '') === 'keycloak_inbox'
        && ($this->simulation || empty($payload['issuer']) || empty($payload['subject']))) {
        throw new \DomainException('Inbox execution requires an associated real subject.');
      }
      $expired = self::expiredPreparation($operation, $this->now());
      if ($recoveryRevision !== NULL) {
        $sent = $this->database->select($this->tables['generation'], 'g')->condition('request_id', $id)->countQuery()->execute()->fetchField();
        if ($this->simulation || (int) $request['revision'] !== $recoveryRevision
          || (!in_array($operation['state'], ['conflict', 'unknown'], TRUE) && !$expired) || $sent
          || !empty($payload['issuer']) || !empty($payload['subject'])) {
          throw new \DomainException('Recovery requires an unsent unresolved preparation.');
        }
      }
      elseif ($operation['state'] !== 'queued') {
        throw new \DomainException('Operation cannot be blindly replayed.');
      }
      $changes = [
        'state' => 'in_progress',
        'fence' => (int) $operation['fence'] + 1,
        'lease_until' => $this->now() + 60,
        'executor' => $actor,
      ];
      $this->unchanged('operation', $operation);
      if ($recoveryRevision !== NULL && $expired) {
        ($this->evidence)('provisioning.unknown', $id, []);
        $this->unchanged('operation', $operation);
      }
      $this->update('operation', $id, $changes);
      ($this->evidence)($recoveryRevision === NULL ? 'provisioning.started' : 'provisioning.recovery_started', $id, []);
      $this->recheck($request, $grant, $actor);
      $this->unchanged('operation', $operation, $changes);
      return ['fence' => $changes['fence'], 'payload' => $payload];
    });
  }

  /**
   * Display hint only; recovery still requires current authority and revision.
   */
  public static function expiredPreparation(array $operation, int $now): bool {
    return ($operation['state'] ?? NULL) === 'in_progress'
      && (int) ($operation['lease_until'] ?? 0) > 0
      && (int) $operation['lease_until'] <= $now;
  }

  /**
   * Records a known failure or uncertainty without allowing an automatic retry.
   */
  public function fail(string $id, int $fence, string $outcome): void {
    if (!in_array($outcome, ['failed', 'conflict', 'unknown'], TRUE)) {
      throw new \InvalidArgumentException('Invalid provisioning outcome.');
    }
    $this->transaction(function () use ($id, $fence, $outcome): void {
      $request = $this->row('request', $id);
      $operation = $this->fenced($id, $fence);
      $this->update('operation', $id, ['state' => $outcome]);
      ($this->evidence)('provisioning.' . $outcome, $id, []);
      $this->unchanged('request', $request);
      $this->unchanged('operation', $operation, ['state' => $outcome]);
    });
  }

  /**
   * Pins identity and unknown notification before the host performs transport.
   */
  public function complete(string $id, int $fence, array $identity, \Closure $reference): array {
    if (count($identity) !== 2 || array_diff(array_keys($identity), ['issuer', 'subject'])
      || !is_string($identity['issuer']) || $identity['issuer'] === ''
      || !is_string($identity['subject']) || $identity['subject'] === '') {
      throw new \InvalidArgumentException('Use an exact provider principal.');
    }
    return $this->transaction(function () use ($id, $fence, $identity, $reference): array {
      [$request, $grant, $actor] = $this->context($id);
      $payload = $this->payload($request);
      if ((!empty($payload['issuer']) || !empty($payload['subject']))
        && (($payload['issuer'] ?? NULL) !== $identity['issuer'] || ($payload['subject'] ?? NULL) !== $identity['subject'])) {
        throw new \DomainException('The prepared principal differs from approved context.');
      }
      $operation = $this->fenced($id, $fence);
      $query = $this->database->select($this->tables['identity'], 'i')->fields('i');
      $query->condition('uid', $request['uid'])->range(0, 2)->forUpdate();
      $links = $query->execute()->fetchAll();
      $existing = $links ? (array) $links[0] : NULL;
      if (count($links) > 1 || ($existing && ($existing['issuer'] !== $identity['issuer'] || $existing['subject'] !== $identity['subject'] || (bool) $existing['simulation'] !== $this->simulation))) {
        throw new \DomainException('An existing identity binding cannot be replaced.');
      }
      if (!$existing) {
        $identityId = bin2hex(random_bytes(16));
        $this->insert('identity', ['id' => $identityId] + $identity + [
          'uid' => $request['uid'],
          'verified' => 0,
          'simulation' => (int) $this->simulation,
        ]);
        $existing = $this->row('identity', $identityId);
      }
      $last = $this->latest($id);
      $delivery = $this->generation($request, $last ? (int) $last['number'] + 1 : 1, $reference);
      $this->update('operation', $id, ['state' => 'notifying']);
      ($this->evidence)('invite.generation_created', $id, []);
      ($this->evidence)('notify.attempted', $id, []);
      $delivery['attempt'] = $this->notifications->preparationAttempt($id, $delivery['generation'], $fence);
      $now = $this->recheck($request, $grant, $actor);
      $this->unchanged('operation', $operation, ['state' => 'notifying']);
      $this->unchanged('identity', $existing);
      $this->verifyDelivery($delivery);
      if ((int) $operation['lease_until'] <= $now) {
        throw new \DomainException('Worker lease expired during preparation.');
      }
      unset($delivery['stored_generation'], $delivery['stored_notification']);
      return $delivery;
    });
  }

  /**
   * Supersedes a known delivery at most three times, never an uncertain send.
   */
  public function resend(string $id, int $revision, \Closure $reference): array {
    return $this->transaction(function () use ($id, $revision, $reference): array {
      [$request, $grant, $actor] = $this->context($id);
      $previous = $this->latest($id);
      if ((int) $request['revision'] !== $revision || !$previous
        || $previous['state'] !== 'active' || (int) $previous['number'] >= 4) {
        throw new \DomainException('Resend limit or invitation state refuses this request.');
      }
      $notification = $this->row('notification', $previous['id']);
      if ($notification['generation_id'] !== $previous['id'] || $notification['state'] === 'unknown') {
        throw new \DomainException('Unknown delivery must be reconciled before resend.');
      }
      $this->update('generation', $previous['id'], ['state' => 'superseded']);
      $delivery = $this->generation($request, (int) $previous['number'] + 1, $reference);
      ($this->evidence)('invite.generation_created', $id, []);
      ($this->evidence)('notify.attempted', $id, []);
      $this->recheck($request, $grant, $actor);
      $this->unchanged('generation', $previous, ['state' => 'superseded']);
      $this->unchanged('notification', $notification);
      $this->verifyDelivery($delivery);
      unset($delivery['stored_generation'], $delivery['stored_notification']);
      return $delivery;
    });
  }

  /**
   * Rejects malformed stored context before committing a worker lease.
   */
  private function payload(array $request): array {
    $payload = json_decode($request['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
      throw new \DomainException('Stored request context is invalid.');
    }
    return $payload;
  }

  /**
   * Loads the approved request first, retaining immutable callback baselines.
   */
  private function context(string $id): array {
    $request = $this->row('request', $id);
    $grant = $this->row('grant', $id);
    $actor = $this->actor();
    if ($request['state'] !== 'approved' || $grant['state'] !== 'pending'
      || $grant['request_id'] !== $id || (int) $grant['uid'] !== (int) $request['uid']
      || (int) $grant['profile_id'] !== (int) $request['profile_id']
      || (bool) $grant['simulation'] !== $this->simulation) {
      throw new \DomainException('Execution mode or grant mismatch.');
    }
    $this->recheck($request, $grant, $actor);
    return [$request, $grant, $actor];
  }

  /**
   * Keeps mutable callback parameters separate from the stored baselines.
   */
  private function validateContext(array $request): void {
    ($this->validate)($request);
  }

  /**
   * Rechecks current policy and all stored inputs after callback boundaries.
   */
  private function recheck(array $request, array $grant, int $actor): int {
    $this->validateContext($request);
    $now = $this->now();
    if ($this->actor() !== $actor) {
      throw new \DomainException('Dispatch executor changed.');
    }
    $this->unchanged('request', $request);
    $this->unchanged('grant', $grant);
    return $now;
  }

  /**
   * Writes a generation, with the notification durably unknown before sending.
   */
  private function generation(array $request, int $number, \Closure $reference): array {
    $generation = bin2hex(random_bytes(16));
    $expires = $this->now() + 604800;
    $ref = $this->reference($reference, $generation);
    if (!is_string($ref) || $ref === '') {
      throw new \DomainException('Missing notification reference.');
    }
    $this->insert('generation', [
      'id' => $generation,
      'request_id' => $request['id'],
      'number' => $number,
      'state' => 'active',
      'expires' => $expires,
    ]);
    $this->insert('notification', [
      'id' => $generation,
      'generation_id' => $generation,
      'state' => 'unknown',
      'provider_ref' => $ref,
    ]);
    return [
      'generation' => $generation,
      'expires' => $expires,
      'payload' => $this->payload($request),
      'stored_generation' => $this->row('generation', $generation),
      'stored_notification' => $this->row('notification', $generation),
    ];
  }

  /**
   * Does not let a by-reference adapter replace the generated identifier.
   */
  private function reference(\Closure $reference, string $generation): mixed {
    return $reference($generation);
  }

  /**
   * Verifies newly written delivery records after required evidence callbacks.
   */
  private function verifyDelivery(array $delivery): void {
    $this->unchanged('generation', $delivery['stored_generation']);
    $this->unchanged('notification', $delivery['stored_notification']);
  }

  /**
   * Reads the latest generation under the shared request lock.
   */
  private function latest(string $id): array|false {
    $query = $this->database->select($this->tables['generation'], 'g')->fields('g');
    $query->condition('request_id', $id)->orderBy('number', 'DESC')->range(0, 1)->forUpdate();
    return $query->execute()->fetchAssoc();
  }

  /**
   * Requires the original live worker fence.
   */
  private function fenced(string $id, int $fence): array {
    $operation = $this->row('operation', $id);
    if ($fence < 1 || (int) $operation['fence'] !== $fence || $operation['state'] !== 'in_progress' || (int) $operation['lease_until'] <= $this->now()) {
      throw new \DomainException('Worker lease is stale.');
    }
    return $operation;
  }

  /**
   * Validates the current executor without inventing authority from input.
   */
  private function actor(): int {
    $actor = ($this->executor)();
    if (!is_int($actor) || $actor < 0) {
      throw new \DomainException('Dispatch executor unavailable.');
    }
    return $actor;
  }

  /**
   * Uses validated wall-clock seconds for bounded leases and invitations.
   */
  private function now(): int {
    $now = ($this->clock)();
    if (!is_int($now) || $now < 1) {
      throw new \DomainException('Dispatch time unavailable.');
    }
    return $now;
  }

  /**
   * Refuses callback writes, preserving database scalar types exactly.
   */
  private function unchanged(string $table, array $original, array $changes = []): void {
    $expected = $original;
    foreach ($changes as $field => $value) {
      $expected[$field] = is_int($original[$field]) ? (int) $value : (string) $value;
    }
    if ($this->row($table, $original['id']) !== $expected) {
      throw new \DomainException('Dispatch context changed.');
    }
  }

  /**
   * Effects can follow only committed owned READ COMMITTED root scopes.
   */
  private function transaction(\Closure $callback): mixed {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Dispatch requires an owned root transaction.');
    }
    if ($this->database->driver() === 'mysql') {
      $this->database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $transaction = $this->database->startTransaction();
    try {
      if ($this->database->driver() === 'pgsql' && $this->database->query('SHOW transaction_isolation')->fetchField() !== 'read committed') {
        throw new \LogicException('Dispatch requires READ COMMITTED.');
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
   * Uses current locked rows after acquiring the shared request lock.
   */
  private function row(string $table, string $id): array {
    $query = $this->database->select($this->tables[$table], 'r')->fields('r');
    $query->condition('id', $id)->forUpdate();
    return $query->execute()->fetchAssoc() ?: throw new \DomainException('Record unavailable.');
  }

  /**
   * Writes journal-owned fields under the request lock.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->database->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

  /**
   * Inserts only explicitly constructed journal records.
   */
  private function insert(string $table, array $fields): void {
    $this->database->insert($this->tables[$table])->fields($fields)->execute();
  }

}
