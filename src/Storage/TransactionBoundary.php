<?php

declare(strict_types=1);

namespace Drupal\agency\Storage;

use Drupal\Core\Database\Transaction;
use Drupal\Core\Database\Transaction\TransactionManagerBase;

/**
 * Commits and unwinds caller-owned transaction scopes for Agency modules.
 *
 * Agency modules share this boundary instead of keeping local copies. It is
 * not an API for other projects. The caller owns the transaction and calls
 * commit() inside its own try/catch, so a failed COMMIT or RELEASE SAVEPOINT
 * reaches the caller's recovery path.
 */
final class TransactionBoundary {

  /**
   * Commits the root transaction or releases the savepoint now.
   *
   * @param \Drupal\Core\Database\Transaction|null $transaction
   *   The open root transaction or savepoint owned by the caller.
   *
   * @throws \LogicException
   *   When no transaction is supplied.
   */
  public static function commit(?Transaction $transaction): void {
    if ($transaction === NULL) {
      throw new \LogicException('A transaction is required.');
    }
    $transaction->commitOrRelease();
  }

  /**
   * Reads the managed scopes by ID and in transaction order.
   *
   * Core exposes scope names but keeps the actual stack accessor protected.
   * A name can be reused, so retain the IDs from the supported core manager.
   *
   * @return array<string, \Drupal\Core\Database\Transaction\StackItem>
   *   The root followed by any active savepoints.
   */
  public static function stack(TransactionManagerBase $manager): array {
    return (new \ReflectionMethod(TransactionManagerBase::class, 'stack'))->invoke($manager);
  }

  /**
   * Checks whether the original scope still belongs to the active stack.
   *
   * @param list<string> $expected
   *   The original stack through the owned scope.
   * @param list<string> $active
   *   Current managed stack IDs.
   */
  public static function containsScope(array $expected, array $active): bool {
    return $expected !== [] && array_slice($active, 0, count($expected)) === $expected;
  }

  /**
   * Rolls back an owned boundary after unwinding retained descendants.
   *
   * @param \Drupal\Core\Database\Transaction\TransactionManagerBase $manager
   *   The still-active original manager.
   * @param list<string> $expected
   *   The original stack through the owned scope.
   * @param \Drupal\Core\Database\Transaction $boundary
   *   The exact transaction or savepoint owned by this operation.
   */
  public static function rollbackScope(TransactionManagerBase $manager, array $expected, Transaction $boundary): void {
    $active = self::stack($manager);
    if (!self::containsScope($expected, array_keys($active))) {
      throw new \LogicException('The original transaction scope is unavailable.');
    }
    $descendants = array_slice($active, count($expected), preserve_keys: TRUE);
    foreach (array_reverse($descendants, preserve_keys: TRUE) as $id => $item) {
      $manager->rollback($item->name, $id);
    }
    $boundary->rollBack();
  }

}
