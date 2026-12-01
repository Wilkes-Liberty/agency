<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;

/**
 * Stores original action intents and fences their claimed outcomes.
 *
 * Explicit internal storage mapping only. Source eligibility, authorization,
 * quarantine and transport/reconciliation remain the caller's responsibility.
 * No default hatch, schema or delivery service is installed.
 */
final class OutboxReceipts {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly string $table,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('Invalid outbox storage mapping.');
    }
  }

  /**
   * Joins the receipt transaction without mutating an existing intent.
   */
  public function record(array $fields): bool {
    $names = [
      'submission_uuid', 'action', 'submission_id', 'idempotency_key',
      'request_type_id', 'actor_uid', 'effective_uid',
    ];
    if (array_diff(array_keys($fields), $names) || array_diff($names, array_keys($fields))) {
      throw new \InvalidArgumentException('Invalid outbox receipt fields.');
    }
    foreach (['submission_uuid' => 128, 'action' => 32] as $name => $length) {
      if (!is_string($fields[$name]) || !preg_match('/^[A-Za-z0-9_.:-]{1,' . $length . '}$/D', $fields[$name])) {
        throw new \InvalidArgumentException('Invalid outbox receipt identity.');
      }
    }
    if ($fields['idempotency_key'] !== $fields['submission_uuid'] . ':' . $fields['action']
      || !is_string($fields['request_type_id']) || strlen($fields['request_type_id']) > 128) {
      throw new \InvalidArgumentException('Invalid outbox receipt metadata.');
    }
    foreach (['submission_id' => 1, 'actor_uid' => 0, 'effective_uid' => 0] as $name => $minimum) {
      if (!is_int($fields[$name]) || $fields[$name] < $minimum) {
        throw new \InvalidArgumentException('Invalid outbox receipt subject.');
      }
    }
    return $this->database->merge($this->table)
      ->keys(['submission_uuid' => $fields['submission_uuid'], 'action' => $fields['action']])
      ->insertFields($fields)->execute() === Merge::STATUS_INSERT;
  }

  /**
   * Loads the current durable snapshot without changing its ownership.
   *
   * @phpstan-impure
   */
  public function load(string $uuid, string $action): ?object {
    return $this->database->select($this->table, 'o')->fields('o')
      ->condition('submission_uuid', $uuid)->condition('action', $action)
      ->execute()->fetchObject() ?: NULL;
  }

  /**
   * Lists only due active intents; this does not claim or dispatch them.
   *
   * @phpstan-impure
   */
  public function due(int $limit): array {
    if ($limit < 1 || $limit > 10000) {
      throw new \InvalidArgumentException('Invalid outbox drain limit.');
    }
    return $this->database->select($this->table, 'o')->fields('o', ['submission_uuid', 'action'])
      ->condition('state', ['queued', 'running'], 'IN')
      ->condition('available', $this->time->getCurrentTime(), '<=')
      ->orderBy('available')->orderBy('submission_uuid')->orderBy('action')
      ->range(0, $limit)->execute()->fetchAll();
  }

  /**
   * Claims the observed attempt only after its transaction and lease end.
   *
   * @phpstan-impure
   */
  public function claim(object $row): ?object {
    if ($this->database->inTransaction() || !in_array($row->state, ['queued', 'running'], TRUE)) {
      return NULL;
    }
    $now = $this->time->getCurrentTime();
    $claimed = $this->database->update($this->table)
      ->fields(['state' => 'running', 'available' => $now + 180])
      ->expression('attempt', 'attempt + 1')
      ->condition('submission_uuid', $row->submission_uuid)->condition('action', $row->action)
      ->condition('state', $row->state)->condition('attempt', $row->attempt)
      ->condition('available', $now, '<=')->execute();
    if (!$claimed) {
      return NULL;
    }
    $claimedRow = clone $row;
    $claimedRow->state = 'running';
    $claimedRow->attempt = (int) $row->attempt + 1;
    $claimedRow->available = $now + 180;
    return $claimedRow;
  }

  /**
   * Records an outcome only while its observed attempt still owns the row.
   */
  public function finish(object $row, string $state, string $result = '', string $error = ''): bool {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Outbox completion requires an independent transaction.');
    }
    if (!in_array($state, ['queued', 'succeeded', 'dead', 'pending_reconcile'], TRUE)
      || strlen($result) > 255 || strlen($error) > 255) {
      throw new \InvalidArgumentException('Invalid outbox outcome.');
    }
    if (!in_array($row->state, ['queued', 'running'], TRUE)) {
      return FALSE;
    }
    return (bool) $this->database->update($this->table)->fields([
      'state' => $state,
      'result_ref' => $result,
      'last_error_class' => $error,
      'available' => $this->time->getCurrentTime() + 300,
    ])->condition('submission_uuid', $row->submission_uuid)->condition('action', $row->action)
      ->condition('state', $row->state)->condition('attempt', $row->attempt)->execute();
  }

}
