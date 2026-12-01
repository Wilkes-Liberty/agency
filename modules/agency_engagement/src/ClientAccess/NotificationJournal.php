<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Persists client notification observations without granting access or sending.
 *
 * @internal
 */
final class NotificationJournal {

  /**
   * Constructs a journal over installed request and notification storage.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared transaction connection for requests, notifications and evidence.
   * @param array $tables
   *   Map: request, grant, generation, notification, operation and outbox.
   *   Request/grant/operation IDs coincide; notification IDs equal generations.
   * @param \Closure $authorize
   *   Checks current authority for capture, transport or receipt. Returns
   *   a stable actor ID, positive for transport; zero is allowed for an
   *   authenticated callback or internal receipt. The host authenticates and
   *   verifies provider signatures before calling capture; payload is no grant.
   * @param \Closure $evidence
   *   Persists required evidence on this connection: operation, ID, metadata.
   *   Throws on failure and performs no external transport effects.
   * @param \Closure $now
   *   Returns the current wall-clock timestamp.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly \Closure $authorize,
    private readonly \Closure $evidence,
    private readonly \Closure $now,
  ) {
    $required = ['request', 'grant', 'generation', 'notification', 'operation', 'outbox'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Invalid client notification storage mapping.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid client notification table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Client notification tables must be distinct.');
    }
  }

  /**
   * Records an authenticated capture observation and its immutable event ID.
   *
   * The host supplies the exact expected capture reference from its adapter.
   * No provider payload can select the transport or authenticate this command.
   */
  public function capture(array $event, string $expectedReference): void {
    $this->validateEvent($event);
    $actor = $this->actor('capture');
    $invite = $this->row('generation', $event['generation'], FALSE);
    $this->transaction(function () use ($event, $expectedReference, $actor, $invite): void {
      $id = $invite['request_id'];
      $this->row('request', $id);
      $current = $this->row('generation', $event['generation']);
      $grant = $this->row('grant', $id);
      $notification = $this->row('notification', $event['generation']);
      $this->recheck('capture', $actor);
      $this->validateEvent($event);
      if ($current['request_id'] !== $id || (int) $grant['simulation'] !== 0
        || $notification['generation_id'] !== $event['generation']
        || $expectedReference === '' || $notification['provider_ref'] !== $expectedReference) {
        throw new \DomainException('The generation has no capture transport receipt.');
      }
      if (in_array($notification['state'], ['failed', 'bounced'], TRUE)
        || ($notification['state'] === 'accepted' && $event['state'] === 'unknown')) {
        throw new \DomainException('Stale capture observation.');
      }
      $this->insert('outbox', [
        'id' => hash('sha256', 'capture:' . $event['event']),
        'request_id' => $id,
        'kind' => 'capture_event',
        'state' => 'observed',
        'payload' => json_encode($event, JSON_THROW_ON_ERROR),
      ]);
      $this->update('notification', $event['generation'], ['state' => $event['state']]);
      ($this->evidence)('notify.' . $event['state'], $id, []);
    });
  }

  /**
   * Records an operator-verified transport receipt, even after cancellation.
   *
   * Existing SMTP receipt and outbox identifiers are preserved. The host
   * supplies its transport reference and checks both required permissions.
   * An accepted receipt can never be rewritten as an absent message.
   */
  public function transport(string $id, int $revision, string $generation, string $outcome, string $reference, string $expectedReference): void {
    if (!in_array($outcome, ['accepted', 'bounced', 'not_sent'], TRUE)
      || !preg_match('/^[a-zA-Z0-9._:-]{8,128}$/D', $reference)) {
      throw new \DomainException('An explicit transport receipt is required.');
    }
    $actor = $this->actor('transport');
    $this->transaction(function () use ($id, $revision, $generation, $outcome, $reference, $expectedReference, $actor): void {
      $request = $this->row('request', $id);
      $invite = $this->row('generation', $generation);
      $notification = $this->row('notification', $generation);
      $this->recheck('transport', $actor);
      if ((int) $request['revision'] !== $revision || !in_array($request['state'], ['approved', 'cancelled'], TRUE)) {
        throw new \DomainException('Stale request revision or state.');
      }
      if ($invite['request_id'] !== $id || $notification['generation_id'] !== $generation
        || $expectedReference === '' || $notification['provider_ref'] !== $expectedReference
        || !in_array($notification['state'], ['unknown', 'accepted'], TRUE)) {
        throw new \DomainException('The generation has no reconcilable SMTP receipt.');
      }
      if ($outcome === 'not_sent' && $notification['state'] !== 'unknown') {
        throw new \DomainException('Only an unknown delivery can be reconciled as not sent.');
      }
      $receipt = hash('sha256', 'smtp:' . $reference);
      $this->insert('outbox', [
        'id' => hash('sha256', $generation . ':' . $outcome . ':' . $receipt),
        'request_id' => $id,
        'kind' => 'smtp_observation',
        'state' => 'observed',
        'payload' => json_encode(['generation' => $generation, 'state' => $outcome, 'receipt_digest' => $receipt], JSON_THROW_ON_ERROR),
      ]);
      $this->update('notification', $generation, ['state' => $outcome === 'not_sent' ? 'failed' : $outcome]);
      ($this->evidence)('notify.' . $outcome, $id, ['receipt_digest' => $receipt]);
    });
  }

  /**
   * Records a synchronous send result without erasing an earlier observation.
   *
   * An initial send also closes the prepare outbox and updates its operation
   * only while still notifying. An explicit resend records only its receipt.
   */
  public function receipt(string $id, string $generation, string $outcome, bool $completePreparation): void {
    if (!in_array($outcome, ['accepted', 'unknown', 'failed', 'bounced'], TRUE)) {
      throw new \DomainException('Invalid notification outcome.');
    }
    $actor = $this->actor('receipt');
    $this->transaction(function () use ($id, $generation, $outcome, $completePreparation, $actor): void {
      $this->row('request', $id);
      $invite = $this->row('generation', $generation);
      $notification = $this->row('notification', $generation);
      $operation = $completePreparation ? $this->row('operation', $id) : NULL;
      $this->recheck('receipt', $actor);
      if ($invite['request_id'] !== $id || $notification['generation_id'] !== $generation) {
        throw new \DomainException('Notification belongs to another request.');
      }
      $outcome = $notification['state'] === 'unknown' ? $outcome : $notification['state'];
      if (!in_array($outcome, ['accepted', 'unknown', 'failed', 'bounced'], TRUE)) {
        throw new \DomainException('Invalid stored notification state.');
      }
      $this->update('notification', $generation, ['state' => $outcome]);
      if ($completePreparation) {
        if ($operation['state'] === 'notifying') {
          $this->update('operation', $id, ['state' => $outcome === 'accepted' ? 'succeeded' : 'unknown']);
        }
        $this->database->update($this->tables['outbox'])->fields(['state' => 'observed'])
          ->condition('request_id', $id)->condition('kind', 'prepare')->execute();
      }
      ($this->evidence)('notify.' . $outcome, $id, []);
    });
  }

  /**
   * Refuses malformed or expired events without coercing untrusted values.
   */
  private function validateEvent(array $event): void {
    if (array_diff(array_keys($event), ['generation', 'event', 'state', 'time'])
      || !is_string($event['generation'] ?? NULL) || !preg_match('/^[a-f0-9]{32}$/D', $event['generation'])
      || !is_string($event['event'] ?? NULL) || !preg_match('/^[a-f0-9]{32}$/D', $event['event'])
      || !is_int($event['time'] ?? NULL) || abs(($this->now)() - $event['time']) > 300
      || !in_array($event['state'] ?? '', ['accepted', 'unknown', 'failed', 'bounced'], TRUE)) {
      throw new \DomainException('Invalid capture observation.');
    }
  }

  /**
   * Reads current host authority without treating provider input as permission.
   */
  private function actor(string $command): int {
    $actor = ($this->authorize)($command);
    if (!is_int($actor) || $actor < ($command === 'transport' ? 1 : 0)) {
      throw new AccessDeniedHttpException('Notification authority is unavailable.');
    }
    return $actor;
  }

  /**
   * A lock wait must not replace the authorized actor or callback authority.
   */
  private function recheck(string $command, int $actor): void {
    if ($this->actor($command) !== $actor) {
      throw new AccessDeniedHttpException('Notification authority changed.');
    }
  }

  /**
   * Completes only this scope; an enclosing transaction remains provisional.
   */
  private function transaction(\Closure $callback): void {
    $transaction = $this->database->startTransaction();
    try {
      $callback();
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Uses current locking reads for decisions on both supported engines.
   */
  private function row(string $table, string $id, bool $lock = TRUE): array {
    $query = $this->database->select($this->tables[$table], 'r')->fields('r')->condition('id', $id);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAssoc() ?: throw new \DomainException('Record unavailable.');
  }

  /**
   * Inserts only journal-assembled fields in explicitly mapped storage.
   */
  private function insert(string $table, array $fields): void {
    $this->database->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Writes notification state while the common request lock is held.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->database->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
