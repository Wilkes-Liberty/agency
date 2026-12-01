<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Local approval decisions and retry intent over explicitly installed tables.
 *
 * @internal
 */
final class ApprovalJournal {

  /**
   * Constructs a journal without installing or activating any storage.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared transactional storage and required evidence connection.
   * @param array $tables
   *   Exact logical table map. Grant uid/profile_id/request_id and approval
   *   request_id/revision pairs require unique installed constraints.
   * @param string $policy
   *   The host's reviewed approval policy identifier.
   * @param \Closure $authorize
   *   Current command authority: command, optional original actor ID. Returns
   *   the authorized actor ID or throws. Commands: submit, approve, reapprove,
   *   retry. Reapprove must require both approval and management authority.
   * @param \Closure $validate
   *   Revalidates host context: persisted request, phase. For submit, check
   *   material freshness. For approve/reapprove, also check original requester
   *   authority and current bind eligibility. For approved, also revalidate
   *   original requester and prepared binding. Must throw on refusal.
   * @param \Closure $evidence
   *   Persists required evidence: operation, request ID, metadata. Shares this
   *   connection, throws on failure and performs no external effects.
   * @param \Closure $now
   *   Returns the current integer wall-clock timestamp.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly string $policy,
    private readonly \Closure $authorize,
    private readonly \Closure $validate,
    private readonly \Closure $evidence,
    private readonly \Closure $now,
  ) {
    $required = ['request', 'approval', 'grant', 'operation', 'outbox', 'generation', 'notification', 'context_history'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)
      || $policy === '' || strlen($policy) > 64) {
      throw new \InvalidArgumentException('Invalid client approval mapping or policy.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid client approval table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Client approval tables must be distinct.');
    }
  }

  /**
   * Submits current material context without approving or preparing effects.
   */
  public function submit(string $id, int $revision): void {
    $this->command('submit', function () use ($id, $revision): void {
      $request = $this->current($id, $revision, ['draft']);
      ($this->validate)($request, 'submit');
      $this->update('request', $id, ['state' => 'submitted', 'revision' => $revision + 1]);
      ($this->evidence)('access.request_submitted', $id, []);
    });
  }

  /**
   * Records a separate approval and pending reservations, never active access.
   */
  public function approve(string $id, int $revision, int $validUntil, bool $simulation = FALSE): void {
    $this->command('approve', function (int $actor) use ($id, $revision, $validUntil, $simulation): void {
      $request = $this->current($id, $revision, ['submitted']);
      ($this->validate)($request, 'approve');
      $this->decision($request, $actor, $validUntil);
      $this->insert('grant', [
        'id' => $id,
        'request_id' => $id,
        'uid' => $request['uid'],
        'profile_id' => $request['profile_id'],
        'state' => 'pending',
        'version' => 1,
        'simulation' => (int) $simulation,
      ]);
      $this->insert('operation', [
        'id' => $id,
        'request_id' => $id,
        'state' => 'queued',
        'fence' => 0,
        'lease_until' => 0,
        'executor' => 0,
      ]);
      $this->queue($id, $revision + 1, 'access.approved');
    });
  }

  /**
   * Reapproves a terminal grant only after denial and delivery are reconciled.
   */
  public function reapprove(string $id, int $revision, int $validUntil): void {
    $this->command('reapprove', function (int $actor) use ($id, $revision, $validUntil): void {
      $request = $this->current($id, $revision, ['approved', 'cancelled', 'submitted']);
      if ($request['state'] === 'submitted') {
        $digest = $this->database->select($this->tables['context_history'], 'h')->fields('h', ['new_digest'])
          ->condition('request_id', $id)->condition('revision', $revision)->execute()->fetchField();
        if (!is_string($digest) || !hash_equals($request['digest'], $digest)) {
          throw new \DomainException('A retained context review is required before reapproval.');
        }
      }
      $grant = $this->row('grant', $id, TRUE);
      if (!in_array($grant['state'], ['suspended', 'revoked'], TRUE) || (int) $grant['audit_pending'] !== 0) {
        throw new \DomainException('Only a terminal grant with persisted denial evidence can be reapproved.');
      }
      $uncertain = $this->database->select($this->tables['generation'], 'g');
      $uncertain->join($this->tables['notification'], 'n', 'n.generation_id = g.id');
      if ($uncertain->condition('g.request_id', $id)->condition('n.state', 'unknown')->countQuery()->execute()->fetchField()) {
        throw new \DomainException('Unknown delivery requires reconciliation before reapproval.');
      }
      ($this->validate)($request, 'reapprove');
      $this->decision($request, $actor, $validUntil);
      $this->database->update($this->tables['generation'])->fields(['state' => 'revoked'])
        ->condition('request_id', $id)->condition('state', ['active', 'consumed'], 'IN')->execute();
      $this->database->update($this->tables['grant'])->fields(['state' => 'pending'])
        ->expression('version', 'version + 1')->condition('id', $id)->execute();
      $this->update('operation', $id, ['state' => 'queued', 'lease_until' => 0]);
      $this->queue($id, $revision + 1, 'access.reapproved');
    });
  }

  /**
   * Queues only a known pre-dispatch failure with a still-current approval.
   */
  public function retry(string $id, int $revision): void {
    $this->command('retry', function () use ($id, $revision): void {
      $request = $this->current($id, $revision, ['approved']);
      $this->approved($request);
      $operation = $this->row('operation', $id, TRUE);
      $sent = $this->database->select($this->tables['generation'], 'g')->condition('request_id', $id)->countQuery()->execute()->fetchField();
      if ($operation['state'] !== 'failed' || $sent) {
        throw new \DomainException('Only a known pre-dispatch failure can retry. Unknown is not failed.');
      }
      $this->update('operation', $id, ['state' => 'queued']);
      ($this->evidence)('access.retry_queued', $id, []);
    });
  }

  /**
   * Revalidates a caller's locked workflow snapshot against current records.
   *
   * PostgreSQL callers may retain their surrounding transaction and its locks.
   * A standalone check grants no reusable authorization after this scope ends.
   */
  public function assertApproved(array $snapshot): void {
    $this->within(function () use ($snapshot): void {
      $request = $this->row('request', $snapshot['id'], TRUE);
      if ($request['state'] !== 'approved'
        || (int) $request['revision'] !== (int) $snapshot['revision']
        || !hash_equals($request['digest'], $snapshot['digest'])) {
        throw new \DomainException('Approval or local grant is no longer valid.');
      }
      $this->approved($request);
    }, TRUE);
  }

  /**
   * Checks current decision, denial, original approver and host material state.
   */
  private function approved(array $request): void {
    $approval = $this->database->select($this->tables['approval'], 'a')->fields('a')
      ->condition('request_id', $request['id'])->condition('revision', $request['revision'])->execute()->fetchAssoc();
    $grant = $this->row('grant', $request['id'], TRUE);
    if (!$approval || !hash_equals($request['digest'], $approval['digest'])
      || (int) $approval['revision'] !== (int) $request['revision'] || (int) $approval['expires'] <= $this->time()
      || !in_array($grant['state'], ['pending', 'active'], TRUE)) {
      throw new \DomainException('Approval or local grant is no longer valid.');
    }
    $this->actor('approve', (int) $approval['approver']);
    ($this->validate)($request, 'approved');
    $this->actor('approve', (int) $approval['approver']);
    if ((int) $approval['expires'] <= $this->time()) {
      throw new \DomainException('Approval expired during current context validation.');
    }
  }

  /**
   * Preserves the separate immutable approval revision and explicit expiry.
   */
  private function decision(array $request, int $actor, int $validUntil): void {
    if ($validUntil <= $this->time()) {
      throw new \InvalidArgumentException('An explicit future approval validity is required.');
    }
    $this->insert('approval', [
      'id' => bin2hex(random_bytes(16)),
      'request_id' => $request['id'],
      'digest' => $request['digest'],
      'revision' => (int) $request['revision'] + 1,
      'approver' => $actor,
      'expires' => $validUntil,
      'policy' => $this->policy,
    ]);
  }

  /**
   * Enqueues local work and evidence atomically without sending anything.
   */
  private function queue(string $id, int $revision, string $operation): void {
    $this->update('request', $id, ['state' => 'approved', 'revision' => $revision]);
    $this->insert('outbox', [
      'id' => bin2hex(random_bytes(16)),
      'request_id' => $id,
      'kind' => 'prepare',
      'state' => 'queued',
      'payload' => '{}',
    ]);
    ($this->evidence)($operation, $id, ['revision_id' => $revision]);
  }

  /**
   * Rechecks the same command actor after context, lock and evidence callbacks.
   */
  private function command(string $command, \Closure $callback): void {
    $this->within(function () use ($command, $callback): void {
      $actor = $this->actor($command);
      $callback($actor);
      if ($this->actor($command) !== $actor) {
        throw new AccessDeniedHttpException('Client approval authority changed.');
      }
    });
  }

  /**
   * Requires current authority and the exact original actor when specified.
   */
  private function actor(string $command, ?int $original = NULL): int {
    $actor = ($this->authorize)($command, $original);
    if (!is_int($actor) || $actor < 1 || ($original !== NULL && $original !== $actor)) {
      throw new AccessDeniedHttpException('Client approval authority is unavailable.');
    }
    return $actor;
  }

  /**
   * Refuses stale snapshots and completes only the scope owned by this call.
   */
  private function within(\Closure $callback, bool $readOnly = FALSE): void {
    if ($this->database->driver() === 'mysql') {
      if ($this->database->inTransaction()) {
        if (!$readOnly || !CurrentReadScope::contains($this->database)) {
          throw new \LogicException('Client approval requires an owned MySQL root transaction.');
        }
      }
      else {
        $this->database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
      }
    }
    $transaction = $this->database->startTransaction();
    try {
      if ($this->database->driver() === 'pgsql'
        && $this->database->query('SHOW transaction_isolation')->fetchField() !== 'read committed') {
        throw new \LogicException('Client approval requires PostgreSQL READ COMMITTED.');
      }
      $callback();
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Locks before comparing the expected state and revision.
   */
  private function current(string $id, int $revision, array $states): array {
    $request = $this->row('request', $id, TRUE);
    if ((int) $request['revision'] !== $revision || !in_array($request['state'], $states, TRUE)) {
      throw new \DomainException('Stale request revision or invalid transition.');
    }
    return $request;
  }

  /**
   * Reads one persisted record, optionally under the workflow lock.
   */
  private function row(string $table, string $id, bool $lock = FALSE): array {
    $query = $this->database->select($this->tables[$table], 'r')->fields('r')->condition('id', $id);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAssoc() ?: throw new \DomainException('Record unavailable.');
  }

  /**
   * Inserts journal-owned fields into an explicit table mapping.
   */
  private function insert(string $table, array $fields): void {
    $this->database->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Updates local state while holding the shared request lock.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->database->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

  /**
   * Rejects an unavailable or malformed clock.
   */
  private function time(): int {
    $now = ($this->now)();
    return is_int($now) ? $now : throw new \UnexpectedValueException('Current approval time is unavailable.');
  }

}
