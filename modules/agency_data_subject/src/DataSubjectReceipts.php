<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject;

use Drupal\agency\Storage\TransactionScope;
use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;

/**
 * Durable receipts for data-subject operations, chained after commit.
 *
 * A receipt names the operator, time, tenant, records and fields. It never
 * holds the identifier searched for or any located, exported or erased value.
 * Audit Chain receives a minimized summary once the receipt has committed.
 */
final class DataSubjectReceipts {

  /**
   * Receipt table.
   */
  public const TABLE = 'agency_data_subject_receipt';

  /**
   * Audit Chain channel.
   */
  public const CHANNEL = 'agency_data_subject';

  /**
   * Operations that write receipts.
   */
  public const OPERATIONS = ['locate', 'export', 'erase'];

  /**
   * Receipt modes.
   */
  public const MODES = ['read', 'dry_run', 'execute'];

  /**
   * Receipt outcomes.
   */
  public const OUTCOMES = ['completed', 'none_found', 'partial', 'refused'];

  /**
   * Keys allowed in a receipt record entry.
   */
  private const RECORD_KEYS = [
    'entity_type',
    'id',
    'uuid',
    'revision_ids',
    'matched_on',
    'fields',
    'ledger_rows',
    'holds',
    'status',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly AuditChainLoggerInterface $logger,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Defines the receipt table.
   */
  public static function schema(): array {
    return [
      'description' => 'Data-subject operation receipts. No searched, exported or erased values.',
      'fields' => [
        'id' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE],
        'operation' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE],
        'mode' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE],
        'outcome' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE],
        'reason' => ['type' => 'varchar_ascii', 'length' => 64, 'not null' => FALSE],
        'tenant_uuid' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE],
        'actor_uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'request_reference' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE, 'default' => ''],
        'identifier_kinds' => ['type' => 'varchar_ascii', 'length' => 32, 'not null' => TRUE],
        'records' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
        'created' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'chained' => ['type' => 'int', 'size' => 'big', 'not null' => FALSE],
        'attempts' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['id'],
      'indexes' => [
        'tenant_created' => ['tenant_uuid', 'created'],
        'chained' => ['chained'],
      ],
    ];
  }

  /**
   * Stores one receipt and returns its UUID.
   *
   * @param string $operation
   *   One of OPERATIONS.
   * @param string $mode
   *   One of MODES.
   * @param string $outcome
   *   One of OUTCOMES.
   * @param string|null $reason
   *   Machine refusal reason, or NULL.
   * @param string $tenant
   *   Tenant UUID.
   * @param int $actor
   *   Operator user ID.
   * @param string $reference
   *   Operator request reference; validated to hold no email or phone.
   * @param list<string> $kinds
   *   Identifier kinds searched: email, phone.
   * @param list<array<string, mixed>> $records
   *   Record entries limited to RECORD_KEYS.
   */
  public function record(
    string $operation,
    string $mode,
    string $outcome,
    ?string $reason,
    string $tenant,
    int $actor,
    string $reference,
    array $kinds,
    array $records,
  ): string {
    if (!in_array($operation, self::OPERATIONS, TRUE)
      || !in_array($mode, self::MODES, TRUE)
      || !in_array($outcome, self::OUTCOMES, TRUE)
      || !Uuid::isValid($tenant)
      || $actor < 1
      || array_diff($kinds, ['email', 'phone']) !== []) {
      throw new \InvalidArgumentException('data_subject_receipt_invalid');
    }
    foreach ($records as $record) {
      if (array_diff(array_keys($record), self::RECORD_KEYS) !== []) {
        throw new \InvalidArgumentException('data_subject_receipt_invalid');
      }
    }
    $id = $this->uuid->generate();
    $this->database->insert(self::TABLE)->fields([
      'id' => $id,
      'operation' => $operation,
      'mode' => $mode,
      'outcome' => $outcome,
      'reason' => $reason,
      'tenant_uuid' => $tenant,
      'actor_uid' => $actor,
      'request_reference' => $reference,
      'identifier_kinds' => implode(',', $kinds),
      'records' => json_encode($records, JSON_THROW_ON_ERROR),
      'created' => $this->time->getCurrentTime(),
      'chained' => NULL,
      'attempts' => 0,
    ])->execute();
    return $id;
  }

  /**
   * Loads one receipt.
   *
   * @return array<string, mixed>|null
   *   The stored receipt with decoded records, or NULL.
   */
  public function load(string $id): ?array {
    $row = $this->database->select(self::TABLE, 'r')->fields('r')
      ->condition('id', $id)->execute()->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $row['records'] = json_decode($row['records'], TRUE, 32, JSON_THROW_ON_ERROR);
    return $row;
  }

  /**
   * Delivers committed receipts to Audit Chain, oldest first.
   *
   * A receipt stays pending when the append fails, including when no signing
   * key is configured. Call only after the receipt transaction committed.
   *
   * @return array{delivered: int, pending: int}
   *   Delivered in this call and still pending.
   */
  public function drain(int $limit = 20): array {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Drain only after the receipt transaction commits.');
    }
    $delivered = 0;
    $limit = max(0, min(500, $limit));
    for ($i = 0; $i < $limit; $i++) {
      $transaction = $this->database->startTransaction();
      try {
        $query = $this->database->select(self::TABLE, 'r')
          ->fields('r', ['id', 'operation', 'mode', 'outcome', 'tenant_uuid', 'records'])
          ->isNull('chained')
          ->orderBy('created')
          ->orderBy('id')
          ->range(0, 1);
        $query->forUpdate();
        $row = $query->execute()->fetchAssoc();
        if (!$row) {
          TransactionScope::commit($transaction);
          break;
        }
        $records = json_decode($row['records'], TRUE, 32, JSON_THROW_ON_ERROR);
        $this->logger->logKeyed(self::CHANNEL, $row['operation'], [
          'receipt_id' => $row['id'],
          'mode' => $row['mode'],
          'outcome' => $row['outcome'],
          'tenant_uuid' => $row['tenant_uuid'],
          'record_count' => is_array($records) ? count($records) : 0,
        ]);
        $this->database->update(self::TABLE)
          ->fields(['chained' => $this->time->getCurrentTime()])
          ->expression('attempts', 'attempts + 1')
          ->condition('id', $row['id'])
          ->execute();
        TransactionScope::commit($transaction);
        $delivered++;
      }
      catch (\Throwable) {
        TransactionScope::rollBack($this->database, $transaction);
        unset($transaction);
        $this->markAttempt();
        break;
      }
    }
    return ['delivered' => $delivered, 'pending' => $this->pending()];
  }

  /**
   * Counts receipts not yet in Audit Chain.
   */
  public function pending(): int {
    return (int) $this->database->select(self::TABLE, 'r')
      ->isNull('chained')->countQuery()->execute()->fetchField();
  }

  /**
   * Records a failed delivery attempt on the oldest pending receipt.
   */
  private function markAttempt(): void {
    try {
      $id = $this->database->select(self::TABLE, 'r')->fields('r', ['id'])
        ->isNull('chained')->orderBy('created')->orderBy('id')->range(0, 1)
        ->execute()->fetchField();
      if (is_string($id)) {
        $this->database->update(self::TABLE)->expression('attempts', 'attempts + 1')
          ->condition('id', $id)->execute();
      }
    }
    catch (\Throwable) {
      // The pending count still reports the undelivered receipt.
    }
  }

}
