<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Psr\Log\LoggerInterface;

/**
 * Qualifies host mappings before constructing intake writers.
 *
 * Default container services stay unavailable. Hosts call these helpers with
 * installed table names, lock prefixes and key-value collections. Incomplete
 * or mismatched mappings refuse instead of falling open. No credentials,
 * Webform entities or vendor gateways are accepted here.
 */
final class IntakeComposition {

  /**
   * Required outbox columns from the receipt-storage contract.
   */
  private const OUTBOX_COLUMNS = [
    'submission_uuid',
    'action',
    'submission_id',
    'idempotency_key',
    'request_type_id',
    'actor_uid',
    'effective_uid',
    'state',
    'attempt',
    'available',
    'result_ref',
    'last_error_class',
  ];

  /**
   * Refuses when the mapped outbox table is missing or incomplete.
   */
  public static function assertOutboxTable(Connection $database, string $table): void {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('intake_outbox_unqualified');
    }
    $schema = $database->schema();
    if (!$schema->tableExists($table)) {
      throw new \LogicException('intake_outbox_unqualified');
    }
    foreach (self::OUTBOX_COLUMNS as $column) {
      if (!$schema->fieldExists($table, $column)) {
        throw new \LogicException('intake_outbox_unqualified');
      }
    }
  }

  /**
   * Refuses an empty or malformed advisory-lock prefix.
   */
  public static function assertLockPrefix(string $lockPrefix): void {
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $lockPrefix)) {
      throw new \InvalidArgumentException('intake_lock_unqualified');
    }
  }

  /**
   * Builds receipt storage after the mapped table qualifies.
   */
  public static function outboxReceipts(
    Connection $database,
    TimeInterface $time,
    string $table,
  ): OutboxReceipts {
    self::assertOutboxTable($database, $table);
    return new OutboxReceipts($database, $time, $table);
  }

  /**
   * Builds the claim/effect coordinator over a qualified receipt store.
   */
  public static function outboxActions(
    Connection $database,
    OutboxReceipts $receipts,
    LockBackendInterface $lock,
    TimeInterface $time,
    string $lockPrefix,
  ): OutboxActions {
    self::assertLockPrefix($lockPrefix);
    return new OutboxActions($database, $receipts, $lock, $time, $lockPrefix);
  }

  /**
   * Builds durable request delivery over a host key-value collection.
   */
  public static function requestDelivery(
    KeyValueStoreInterface $delivery,
    LockBackendInterface $lock,
    LoggerInterface $logger,
    string $lockPrefix,
  ): RequestDelivery {
    self::assertLockPrefix($lockPrefix);
    return new RequestDelivery($delivery, $lock, $logger, $lockPrefix);
  }

  /**
   * Builds governed tools over a qualified delivery marker collection.
   */
  public static function tools(
    KeyValueStoreInterface $delivery,
    string $pendingMarker = RequestDelivery::PENDING_MARKER,
  ): IntakeToolsInterface {
    if ($pendingMarker === '' || strlen($pendingMarker) > 64) {
      throw new \InvalidArgumentException('intake_tools_unqualified');
    }
    return new MappedIntakeTools($delivery, $pendingMarker);
  }

}
