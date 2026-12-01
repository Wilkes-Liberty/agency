<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;

/**
 * Consumes one invitation and activates its existing grant atomically.
 *
 * @internal
 */
final class AcceptanceJournal {

  /**
   * Constructs a journal over explicit installed storage and host policy.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The shared state and required evidence connection.
   * @param array $tables
   *   Exact request, grant, generation and identity mappings.
   * @param bool $simulation
   *   Fixed execution mode; the host separately gates simulation and execution.
   * @param \Closure $principal
   *   Authenticates request, grant and identity; returns the intended UID.
   * @param \Closure $validate
   *   Rechecks approval and material host context for the request or throws.
   *   Both callbacks are read-only, have no effects and may run repeatedly.
   * @param \Closure $evidence
   *   Writes operation, request ID and metadata on the shared connection.
   *   Throws on failure; performs no external effects.
   * @param \Closure $clock
   *   Current integer epoch seconds.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly bool $simulation,
    private readonly \Closure $principal,
    private readonly \Closure $validate,
    private readonly \Closure $evidence,
    private readonly \Closure $clock,
  ) {
    $required = ['request', 'grant', 'generation', 'identity'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Invalid acceptance storage mapping.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid acceptance table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Acceptance tables must be distinct.');
    }
  }

  /**
   * Requires POST and current authority; no identity is created or rebound.
   */
  public function accept(string $generation, string $method): void {
    if ($method !== 'POST') {
      throw new \DomainException('GET never consumes an invitation.');
    }
    if ($this->database->driver() === 'mysql') {
      if ($this->database->inTransaction()) {
        throw new \LogicException('Acceptance requires an owned MySQL root transaction.');
      }
      $this->database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $transaction = $this->database->startTransaction();
    try {
      if ($this->database->driver() === 'pgsql'
        && $this->database->query('SHOW transaction_isolation')->fetchField() !== 'read committed') {
        throw new \LogicException('Acceptance requires PostgreSQL READ COMMITTED.');
      }
      // Discover the request, then use the shared request-first lock order.
      $hint = $this->row('generation', $generation, FALSE);
      $request = $this->row('request', $hint['request_id']);
      $invite = $this->row('generation', $generation);
      $grant = $this->row('grant', $request['id']);
      if ($invite['request_id'] !== $request['id'] || $grant['request_id'] !== $request['id']
        || (int) $grant['uid'] !== (int) $request['uid']
        || (int) $grant['profile_id'] !== (int) $request['profile_id']) {
        throw new \DomainException('revoked');
      }
      $query = $this->database->select($this->tables['identity'], 'i')->fields('i');
      $query->condition('uid', $request['uid'])->range(0, 2)->forUpdate();
      $links = $query->execute()->fetchAll();
      if (count($links) !== 1 || (int) $grant['simulation'] !== (int) $this->simulation) {
        throw new \DomainException('wrong-account');
      }
      $identity = (array) $links[0];
      if ((int) $identity['simulation'] !== (int) $this->simulation
        || $identity['issuer'] === '' || $identity['subject'] === '') {
        throw new \DomainException('wrong-account');
      }
      // Authenticate before returning token-state distinctions to the caller.
      $this->context($request, $grant, $identity);
      if ($invite['state'] === 'consumed') {
        throw new \DomainException('already-used');
      }
      if ($invite['state'] !== 'active' || $grant['state'] !== 'pending' || $request['state'] !== 'approved') {
        throw new \DomainException('revoked');
      }
      $this->validateContext($request);
      $this->context($request, $grant, $identity);
      $this->unexpired($invite);
      $this->unchanged('request', $request);
      $this->unchanged('generation', $invite);
      $this->unchanged('grant', $grant);
      $this->unchanged('identity', $identity);
      $this->update('generation', $generation, ['state' => 'consumed']);
      $this->update('identity', $identity['id'], ['verified' => 1]);
      $this->update('grant', $grant['id'], ['state' => 'active', 'version' => (int) $grant['version'] + 1]);
      $metadata = $this->simulation ? ['outcome' => 'simulation'] : [];
      ($this->evidence)('invite.accepted', $request['id'], $metadata);
      ($this->evidence)('grant.activated', $request['id'], $metadata);
      $this->context($request, $grant, $identity);
      $this->validateContext($request);
      $this->context($request, $grant, $identity);
      $this->unexpired($invite);
      $this->unchanged('request', $request);
      $this->unchanged('generation', $invite, ['state' => 'consumed']);
      $this->unchanged('grant', $grant, ['state' => 'active', 'version' => (int) $grant['version'] + 1]);
      $this->unchanged('identity', $identity, ['verified' => 1]);
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Requires the same intended principal after all host callbacks.
   */
  private function context(array $request, array $grant, array $identity): void {
    $intended = (int) $request['uid'];
    $uid = ($this->principal)($request, $grant, $identity);
    if (!is_int($uid) || $uid <= 1 || $uid !== $intended) {
      throw new \DomainException('wrong-account');
    }
  }

  /**
   * By-reference policy callbacks cannot rewrite the stored snapshot baseline.
   */
  private function validateContext(array $request): void {
    ($this->validate)($request);
  }

  /**
   * Clock callbacks cannot silently extend an expired invitation.
   */
  private function unexpired(array $invite): void {
    $now = ($this->clock)();
    if (!is_int($now) || $now < 1 || (int) $invite['expires'] <= $now) {
      throw new \DomainException('expired');
    }
  }

  /**
   * Refuses state or identity changes made by host callbacks in this scope.
   */
  private function unchanged(string $table, array $original, array $changes = []): void {
    $current = $this->row($table, $original['id']);
    $expected = $original;
    foreach ($changes as $field => $value) {
      // Keep the database driver's scalar types, without conflating NULL/empty.
      $expected[$field] = is_int($original[$field]) ? (int) $value : (string) $value;
    }
    if ($current !== $expected) {
      throw new \DomainException('Acceptance context changed.');
    }
  }

  /**
   * Reads one record, normally under the request-owned lock order.
   */
  private function row(string $table, string $id, bool $lock = TRUE): array {
    $query = $this->database->select($this->tables[$table], 'r')->fields('r')->condition('id', $id);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAssoc() ?: throw new \DomainException('Record unavailable.');
  }

  /**
   * Updates only journal-owned fields inside the shared transaction.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->database->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
