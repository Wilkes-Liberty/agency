<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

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
    if ($transaction !== NULL && version_compare(\Drupal::VERSION, '11.3.0', '>=')) {
      $transaction->commitOrRelease();
    }
    elseif ($transaction !== NULL) {
      // Before commitOrRelease(), this public lifecycle method releases the
      // owned scope. Retain the wrapper so a failed COMMIT can still roll back
      // through its original transaction ID and notify failure callbacks.
      // The later destructor sees the already removed/voided stack item.
      $transaction->__destruct();
    }
    $transaction = NULL;
  }

  /**
   * Preserves the operation error while delivering failed-commit callbacks.
   */
  public static function rollBack(Connection $database, ?Transaction $transaction): void {
    if ($transaction === NULL) {
      return;
    }
    try {
      $transaction->rollBack();
      return;
    }
    catch (\Throwable) {
      // Deferred constraints can end the native transaction before Drupal's.
    }
    try {
      $manager = $database->transactionManager();
      if (!$manager->has($transaction->name()) || !$manager->inTransaction()) {
        return;
      }
      $client = $database->getClientConnection();
      if ($client instanceof \PDO && !$client->inTransaction()) {
        $client->beginTransaction();
        $transaction->rollBack();
      }
    }
    catch (\Throwable) {
      // Never replace the original failure or return a success receipt.
    }
  }

}
