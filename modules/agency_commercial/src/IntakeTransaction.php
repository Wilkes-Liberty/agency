<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;

/**
 * Completes intake transactions and recovers deferred PostgreSQL failures.
 *
 * @internal
 */
final class IntakeTransaction {

  /**
   * Commits or releases the owned scope before exposing its result.
   *
   * @param-out null $transaction
   */
  public static function commit(?Transaction &$transaction): void {
    TransactionScope::commit($transaction);
  }

  /**
   * Preserves the operation error while delivering failed-commit callbacks.
   */
  public static function rollBack(Connection $database, ?Transaction $transaction): void {
    TransactionScope::rollBack($database, $transaction);
  }

}
