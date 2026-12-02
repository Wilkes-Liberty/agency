<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;

/**
 * Preserves complete original-input receipts alongside copied activity history.
 *
 * Mandatory guards qualify the complete source, projection, current actor and
 * writer exclusion. A hash or projection is not authority. Missing historical
 * receipts stay missing; current values cannot recreate original input hashes.
 * The enclosing coordinator must reconcile history and receipts before commit.
 *
 * @internal
 */
final class ActivityReceiptCopy {

  public const TABLE = 'agency_activity_request';

  public function __construct(
    private readonly Connection $database,
    private readonly \Closure $assertCopy,
    private readonly \Closure $recordEvidence,
  ) {}

  /**
   * Copies an empty target or verifies an exact complete prior copy.
   */
  public function restore(array $receipts, PipelineProjection $projection): void {
    $this->boundary();
    $manager = $this->database->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      throw new CommercialRefusal('activity_receipt_transaction_required');
    }
    $transaction = $this->database->startTransaction('agency_activity_receipts_' . bin2hex(random_bytes(12)));
    $boundary = $this->boundary();
    $scope = array_keys(TransactionBoundary::stack($manager));
    try {
      ($this->assertCopy)($receipts, $projection);
      $boundary();
      $expected = self::normalize($receipts, $projection);
      $actual = $this->read();
      if ($actual !== [] && $actual !== $expected) {
        throw new CommercialRefusal('activity_receipt_conflict');
      }
      if ($actual === [] && $expected !== []) {
        foreach ($expected as $row) {
          $this->database->insert(self::TABLE)->fields($row)->execute();
        }
        ($this->recordEvidence)($expected, $projection);
        $boundary();
      }
      ($this->assertCopy)($receipts, $projection);
      $boundary();
      if ($this->read() !== $expected) {
        throw new CommercialRefusal('activity_receipt_changed');
      }
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      try {
        if ($transaction !== NULL && $this->database->transactionManager() === $manager
          && TransactionBoundary::containsScope($scope, array_keys(TransactionBoundary::stack($manager)))) {
          TransactionBoundary::rollbackScope($manager, $scope, $transaction);
        }
      }
      catch (\Throwable) {
        TransactionScope::rollBack($this->database, $transaction);
      }
      throw $error;
    }
  }

  /**
   * Compares actual locked custody under a separate caller-owned read guard.
   *
   * Any callback failure requires the enclosing caller to roll back its root.
   */
  public function reconcile(array $receipts, PipelineProjection $projection, \Closure $assertRead): void {
    $boundary = $this->boundary();
    $assertRead();
    $boundary();
    $expected = self::normalize($receipts, $projection);
    if ($this->read() !== $expected) {
      throw new CommercialRefusal('activity_receipt_changed');
    }
    $assertRead();
    $boundary();
    if ($this->read() !== $expected) {
      throw new CommercialRefusal('activity_receipt_changed');
    }
  }

  /**
   * Validates opaque receipts against the original default activity identity.
   */
  public static function normalize(array $receipts, PipelineProjection $projection): array {
    $activities = [];
    foreach ($projection->records()['agency_activity'] ?? [] as $root) {
      $revision = $root['revisions'][$root['default_revision_id']] ?? [];
      $activities[$root['id']] = $revision['fields']['idempotency_key'][0]['value'] ?? NULL;
    }
    $normalized = [];
    foreach ($receipts as $row) {
      if (!is_array($row) || count($row) !== 3
        || !is_string($row['request_key'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $row['request_key'])
        || !is_string($row['input_hash'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $row['input_hash'])
        || !(is_int($row['activity_id'] ?? NULL) || is_string($row['activity_id'] ?? NULL))
        || !preg_match('/^[1-9][0-9]*$/D', (string) $row['activity_id'])
        || (string) (int) $row['activity_id'] !== (string) $row['activity_id']
        || ($activities[(int) $row['activity_id']] ?? NULL) !== $row['request_key']
        || isset($normalized[$row['request_key']])) {
        throw new CommercialRefusal('activity_receipt_invalid');
      }
      $normalized[$row['request_key']] = [
        'request_key' => $row['request_key'],
        'input_hash' => $row['input_hash'],
        'activity_id' => (int) $row['activity_id'],
      ];
    }
    ksort($normalized, SORT_STRING);
    return array_values($normalized);
  }

  /**
   * Uses current locking SQL rather than a repeatable-read snapshot.
   */
  private function read(): array {
    $query = $this->database->select(self::TABLE, 'r')->fields('r')->orderBy('request_key');
    $query->forUpdate();
    $rows = array_map(static fn(object $row): array => (array) $row, $query->execute()->fetchAll());
    foreach ($rows as &$row) {
      $row['activity_id'] = (int) $row['activity_id'];
    }
    unset($row);
    return $rows;
  }

  /**
   * Captures the exact enclosing transaction and native database connection.
   */
  private function boundary(): \Closure {
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO || !$client->inTransaction() || !$this->database->inTransaction()) {
      throw new CommercialRefusal('activity_receipt_transaction_required');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    return function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client->inTransaction() || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new CommercialRefusal('activity_receipt_transaction_changed');
      }
    };
  }

}
