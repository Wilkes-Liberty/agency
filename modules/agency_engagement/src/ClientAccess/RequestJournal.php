<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Durable local client request preparation, minimized inspection and denial.
 *
 * @internal
 */
final class RequestJournal {

  /**
   * Constructs a journal over explicitly installed transactional tables.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared request, evidence and outbox connection (PostgreSQL or MySQL).
   * @param array $tables
   *   Exact logical-to-installed table map. Request key_hash must be unique;
   *   operation/grant IDs equal request IDs. No tables are installed here.
   * @param \Closure $authorize
   *   Checks current command authority; returns the actor ID.
   * @param \Closure $evidence
   *   Persists required evidence on this connection: operation, ID, metadata.
   *   Throws on failure; must not perform external transport effects.
   * @param \Closure $now
   *   Returns the current integer wall-clock timestamp.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly \Closure $authorize,
    private readonly \Closure $evidence,
    private readonly \Closure $now,
  ) {
    $required = ['request', 'operation', 'grant', 'generation', 'notification', 'identity', 'outbox'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Invalid client request storage mapping.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid client request table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Client request tables must be distinct.');
    }
  }

  /**
   * Persists one immutable proposal or replays its exact original identity.
   *
   * The host factory checks language, package, origin, source context and
   * provider-pinned identity after authorization. It returns uid, profile_id,
   * destination and the complete reviewed payload. No identity is matched here.
   * A competing new key may fail at the unique constraint; retry the unchanged
   * command after the winner finishes. Outer scopes remain provisional.
   */
  public function prepare(string $key, \Closure $payload): string {
    if (strlen($key) < 8 || strlen($key) > 128) {
      throw new \InvalidArgumentException('Invalid bounded client request key.');
    }
    return $this->transaction(function () use ($key, $payload): string {
      $actor = $this->actor('prepare');
      $value = $payload();
      if (!is_array($value) || !is_int($value['uid'] ?? NULL) || $value['uid'] < 0
        || !is_int($value['profile_id'] ?? NULL) || $value['profile_id'] < 0
        || !is_string($value['destination'] ?? NULL)) {
        throw new \InvalidArgumentException('Invalid client request payload.');
      }
      $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
      if (json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR) !== $value) {
        throw new \InvalidArgumentException('Client request payload cannot replay exactly.');
      }
      $digest = hash('sha256', $encoded);
      $keyHash = hash('sha256', $key);
      $query = $this->database->select($this->tables['request'], 'r')->fields('r');
      $query->condition('key_hash', $keyHash)->forUpdate();
      $prior = $query->execute()->fetchAssoc();
      $this->recheck('prepare', $actor);
      if ($prior) {
        $original = (new PreparationReceipt($this->database, $this->tables['outbox']))->original($prior);
        if (!hash_equals($original['digest'], $digest) || $original['requester'] !== $actor) {
          throw new \DomainException('Idempotency key conflicts with its original request.');
        }
        return $prior['id'];
      }
      $id = bin2hex(random_bytes(16));
      $this->insert('request', [
        'id' => $id,
        'key_hash' => $keyHash,
        'digest' => $digest,
        'uid' => $value['uid'],
        'profile_id' => $value['profile_id'],
        'requester' => $actor,
        'revision' => 1,
        'state' => $value['uid'] > 0 && $value['profile_id'] > 0 && $value['destination'] !== '' ? 'draft' : 'needs_context',
        'payload' => $encoded,
      ]);
      ($this->evidence)('access.prepared', $id, []);
      return $id;
    });
  }

  /**
   * Returns the preparer's own minimized receipt under current authority.
   */
  public function receipt(string $id): array {
    $actor = $this->actor('receipt');
    $request = $this->row('request', $id);
    if ((int) $request['requester'] !== $actor) {
      throw new \DomainException('This preparation receipt belongs to another actor.');
    }
    return array_intersect_key($request, array_flip(['id', 'state', 'revision']));
  }

  /**
   * Inspects minimized local state without acceptance or external effects.
   */
  public function inspect(string $id): array {
    $this->actor('inspect');
    $request = $this->row('request', $id);
    $result = array_intersect_key($request, array_flip(['id', 'state', 'revision']));
    foreach (['operation', 'grant', 'generation'] as $table) {
      $fields = $table === 'grant' ? ['id', 'state', 'audit_pending'] : ['id', 'state'];
      $query = $this->database->select($this->tables[$table], 'r')->fields('r', $fields)->condition('request_id', $id);
      if ($table === 'generation') {
        $query->orderBy('number', 'DESC');
      }
      $result[$table] = $query->range(0, 1)->execute()->fetchAssoc() ?: NULL;
    }
    $result['notification'] = $result['generation']
      ? $this->database->select($this->tables['notification'], 'n')->fields('n', ['state'])
        ->condition('generation_id', $result['generation']['id'])->execute()->fetchAssoc()
      : NULL;
    $verified = $this->database->select($this->tables['identity'], 'i')->fields('i', ['verified'])
      ->condition('uid', $request['uid'])->execute()->fetchField();
    $result['binding'] = $verified !== FALSE && (int) $verified === 1 ? 'verified' : 'unverified';
    return $result;
  }

  /**
   * Commits local denial and immutable evidence intent under the request lock.
   */
  public function cancel(string $id, int $revision): void {
    $this->transaction(function () use ($id, $revision): void {
      $actor = $this->actor('cancel');
      $request = $this->row('request', $id, TRUE);
      $this->recheck('cancel', $actor);
      if ((int) $request['revision'] !== $revision
        || !in_array($request['state'], ['needs_context', 'draft', 'submitted', 'approved'], TRUE)) {
        throw new \DomainException('Stale request revision or invalid transition.');
      }
      $this->update('request', $id, ['state' => 'cancelled', 'revision' => $revision + 1]);
      $this->database->update($this->tables['grant'])->fields(['state' => 'revoked'])
        ->expression('version', 'version + 1')->condition('id', $id)->execute();
      $this->update('operation', $id, ['state' => 'cancelled']);
      $this->database->update($this->tables['generation'])->fields(['state' => 'revoked'])
        ->condition('request_id', $id)->condition('state', [
          'active',
          'consumed',
        ], 'IN')->execute();
      $version = $this->database->select($this->tables['grant'], 'g')->fields('g', ['version'])
        ->condition('id', $id)->execute()->fetchField();
      $this->denialEvidence('invite.revoked', $id, $actor, $version === FALSE ? $revision + 1 : (int) $version);
    });
  }

  /**
   * Commits local suspension and immutable denial intent despite audit outage.
   */
  public function suspend(string $id): void {
    $this->transaction(function () use ($id): void {
      $actor = $this->actor('suspend');
      $this->row('request', $id, TRUE);
      $grant = $this->row('grant', $id, TRUE);
      $this->recheck('suspend', $actor);
      if (in_array($grant['state'], ['suspended', 'revoked'], TRUE)) {
        return;
      }
      $version = (int) $grant['version'] + 1;
      $this->update('grant', $id, ['state' => 'suspended', 'version' => $version]);
      $this->denialEvidence('grant.suspended', $id, $actor, $version);
    });
  }

  /**
   * Drains bounded audit intent only; it cannot mail, retry or restore access.
   */
  public function drainDenialIntent(string $id): void {
    $this->transaction(function () use ($id): void {
      $actor = $this->actor('drain');
      $this->row('request', $id, TRUE);
      $this->recheck('drain', $actor);
      $query = $this->database->select($this->tables['outbox'], 'o')->fields('o');
      $query->condition('request_id', $id)->condition('kind', 'audit_intent')
        ->condition('state', 'queued')->orderBy('id')->range(0, 100)->forUpdate();
      $intents = $query->execute()->fetchAll();
      foreach ($intents as $intent) {
        $payload = json_decode($intent->payload, TRUE, 512, JSON_THROW_ON_ERROR);
        $metadata = is_array($payload) ? ($payload['metadata'] ?? NULL) : NULL;
        if (!is_array($payload) || !in_array($payload['operation'] ?? NULL, ['invite.revoked', 'grant.suspended'], TRUE)
          || !is_array($metadata) || array_diff(array_keys($metadata), ['actor_uid', 'revision_id', 'decision_at'])
          || !is_int($metadata['actor_uid'] ?? NULL) || $metadata['actor_uid'] < 1
          || !is_int($metadata['revision_id'] ?? NULL) || $metadata['revision_id'] < 1
          || !is_int($metadata['decision_at'] ?? NULL)) {
          throw new \UnexpectedValueException('Retained denial intent is malformed.');
        }
        ($this->evidence)($payload['operation'], $id, $metadata);
        $this->update('outbox', $intent->id, ['state' => 'observed']);
      }
      $this->recheck('drain', $actor);
      $this->refreshAuditPending($id);
    });
  }

  /**
   * Isolates evidence delivery; connection recovery does not prove commit.
   */
  private function denialEvidence(string $operation, string $id, int $actor, int $version): void {
    $now = ($this->now)();
    if (!is_int($now)) {
      throw new \UnexpectedValueException('Current client request time is unavailable.');
    }
    $metadata = [
      'actor_uid' => $actor,
      'revision_id' => $version,
      'decision_at' => $now,
    ];
    $intent = bin2hex(random_bytes(16));
    $this->insert('outbox', [
      'id' => $intent,
      'request_id' => $id,
      'kind' => 'audit_intent',
      'state' => 'queued',
      'payload' => json_encode(['operation' => $operation, 'metadata' => $metadata], JSON_THROW_ON_ERROR),
    ]);
    $this->update('grant', $id, ['audit_pending' => 1, 'denied_by' => $actor, 'denied_at' => $now]);
    $this->database->update($this->tables['outbox'])->fields(['state' => 'cancelled'])
      ->condition('request_id', $id)->condition('kind', 'prepare')->condition('state', 'queued')->execute();
    // Suppress delivery errors only after SQL confirms rollback to this
    // original savepoint. Best-effort Drupal scope cleanup can recover a
    // connection after a deadlock but cannot prove the denial survived.
    $savepoint = 'agency_client_audit_' . bin2hex(random_bytes(8));
    $this->database->query('SAVEPOINT ' . $savepoint);
    try {
      ($this->evidence)($operation, $id, $metadata);
      $this->update('outbox', $intent, ['state' => 'observed']);
      $this->database->query('RELEASE SAVEPOINT ' . $savepoint);
    }
    catch (\Throwable $error) {
      try {
        $this->database->query('ROLLBACK TO SAVEPOINT ' . $savepoint);
        $this->database->query('RELEASE SAVEPOINT ' . $savepoint);
      }
      catch (\Throwable) {
        // The original transaction did not survive. Retry the whole command.
        throw $error;
      }
      // The original transaction survived; denial and its intent may commit.
    }
    $this->refreshAuditPending($id);
  }

  /**
   * New successful evidence cannot erase an older undelivered denial intent.
   */
  private function refreshAuditPending(string $id): void {
    // A caller's MySQL snapshot can predate independently committed intents.
    // Use a current locking existence read, not a snapshot aggregate.
    $query = $this->database->select($this->tables['outbox'], 'o')->fields('o', ['id']);
    $query->condition('request_id', $id)->condition('kind', 'audit_intent')
      ->condition('state', 'queued')->range(0, 1)->forUpdate();
    $pending = $query->execute()->fetchField() !== FALSE;
    $this->update('grant', $id, ['audit_pending' => (int) $pending]);
  }

  /**
   * A context lookup or lock wait cannot replace or revoke the original actor.
   */
  private function recheck(string $command, int $actor): void {
    if ($this->actor($command) !== $actor) {
      throw new AccessDeniedHttpException('Client request authority changed.');
    }
  }

  /**
   * Rejects a missing authority result before any private state is exposed.
   */
  private function actor(string $command): int {
    $actor = ($this->authorize)($command);
    if (!is_int($actor) || $actor < 1) {
      throw new AccessDeniedHttpException('Client request authority is unavailable.');
    }
    return $actor;
  }

  /**
   * Completes only the owned scope before returning a receipt.
   */
  private function transaction(\Closure $callback): mixed {
    $transaction = $this->database->startTransaction();
    try {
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
   * Reads an internal record, optionally under the shared request lock.
   */
  private function row(string $table, string $id, bool $lock = FALSE): array {
    $query = $this->database->select($this->tables[$table], 'r')->fields('r')->condition('id', $id);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAssoc() ?: throw new \DomainException('Record unavailable.');
  }

  /**
   * Inserts only journal-assembled fields into an explicit mapping.
   */
  private function insert(string $table, array $fields): void {
    $this->database->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Updates internal state while the caller holds the request lock.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->database->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
