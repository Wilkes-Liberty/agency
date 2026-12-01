<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;

/**
 * Identifies an owned current-read scope for composed approval validation.
 *
 * @internal
 */
final class CurrentReadScope {

  /**
   * Unique live savepoint witnesses, confined to the owning connection.
   *
   * @var \WeakMap<\Drupal\Core\Database\Connection, string>|null
   */
  private static ?\WeakMap $active = NULL;

  /**
   * Runs one phase; arbitrary ambient MySQL scopes remain forbidden.
   */
  public static function run(Connection $database, \Closure $callback, bool $requireRoot = TRUE): mixed {
    if ($database->inTransaction() && ($requireRoot || $database->driver() === 'mysql')) {
      throw new \LogicException('Client phase requires an owned root transaction.');
    }
    if ($database->driver() === 'mysql') {
      $database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $transaction = $database->startTransaction();
    $witness = NULL;
    try {
      if ($database->driver() === 'pgsql' && $database->query('SHOW transaction_isolation')->fetchField() !== 'read committed') {
        throw new \LogicException('Client phase requires READ COMMITTED.');
      }
      $name = 'agency_current_' . bin2hex(random_bytes(12));
      $witness = $database->startTransaction($name);
      self::$active ??= new \WeakMap();
      self::$active[$database] = $name;
      $result = $callback();
      if (!self::contains($database)) {
        throw new \LogicException('The owned current-read scope was lost.');
      }
      unset(self::$active[$database]);
      TransactionScope::commit($witness);
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($database, $witness);
      TransactionScope::rollBack($database, $transaction);
      throw $error;
    }
    finally {
      if (self::$active !== NULL) {
        unset(self::$active[$database]);
      }
    }
  }

  /**
   * Requires the same live scope, not merely a session isolation default.
   */
  public static function contains(Connection $database): bool {
    $name = self::$active[$database] ?? NULL;
    return $name !== NULL && $database->inTransaction() && $database->transactionManager()->has($name);
  }

}
