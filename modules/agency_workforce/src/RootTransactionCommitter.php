<?php

declare(strict_types=1);

namespace Drupal\agency_workforce;

use Drupal\agency\Storage\TransactionBoundary;
use Drupal\Core\Database\Transaction;

/**
 * Completes the caller-owned root transaction through the shared boundary.
 *
 * The service remains replaceable so tests can inject commit faults.
 */
final class RootTransactionCommitter implements TransactionCommitterInterface {

  /**
   * {@inheritdoc}
   */
  public function commit(?Transaction &$transaction): void {
    TransactionBoundary::commit($transaction);
  }

}
