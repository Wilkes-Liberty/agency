<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Owns one unchanged command transaction and checks callback scope boundaries.
 *
 * Adapters remain responsible for current authorization and transactional-only
 * effects. This helper never grants a record write permit.
 */
final class NativeCommandScope {

  /**
   * Original transaction manager, connection and scope assertion.
   */
  private ?\Closure $boundary = NULL;

  /**
   * Constructs the scope on the shared business/evidence connection.
   */
  public function __construct(private readonly Connection $database) {}

  /**
   * Runs one command, preserving caller rollback and refusing reentry.
   *
   * @param \Closure(): T $operation
   *   Operation whose effects remain inside this connection and transaction.
   *
   * @return T
   *   The completed command result.
   *
   * @template T
   */
  public function run(\Closure $operation): mixed {
    if ($this->boundary !== NULL) {
      throw new \LogicException('contact_writer_reentrant');
    }
    $transaction = $this->database->startTransaction('agency_contact_' . bin2hex(random_bytes(12)));
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase) {
      $transaction->rollBack();
      throw new \LogicException('contact_transaction_unavailable');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    $this->boundary = function (bool $exact = TRUE) use ($manager, $client, $stack): void {
      $current = array_keys(TransactionBoundary::stack($manager));
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client instanceof \PDO || !$client->inTransaction()
        || ($exact ? $current !== $stack : array_slice($current, 0, count($stack)) !== $stack)) {
        throw new \LogicException('contact_transaction_changed');
      }
    };
    try {
      $result = $operation();
      $this->check();
      TransactionBoundary::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      $unchanged = $this->database->transactionManager() === $manager
        && $this->database->getClientConnection() === $client
        && TransactionBoundary::containsScope($stack, array_keys(TransactionBoundary::stack($manager)));
      if ($transaction !== NULL && $unchanged) {
        TransactionBoundary::rollbackScope($manager, $stack, $transaction);
      }
      if (!$unchanged) {
        throw new \LogicException('contact_transaction_changed', 0, $error);
      }
      throw $error;
    }
    finally {
      $this->boundary = NULL;
    }
  }

  /**
   * Checks the original scope, optionally allowing storage's nested savepoints.
   */
  public function check(bool $exact = TRUE): void {
    if ($this->boundary === NULL) {
      throw new \LogicException('contact_transaction_unavailable');
    }
    ($this->boundary)($exact);
  }

  /**
   * A callback cannot replace scopes or mutate the passed record object.
   */
  public function callback(ContentEntityInterface $record, \Closure $operation): mixed {
    $this->check(FALSE);
    $manager = $this->database->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      throw new \LogicException('contact_transaction_unavailable');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    // Validation lazily instantiates optional typed properties, including null
    // address components. Snapshot their complete stored shape first so that
    // materialization is not mistaken for a callback changing business values.
    foreach ($record->getFields(FALSE) as $field) {
      foreach ($field as $item) {
        $item->getProperties(FALSE);
      }
    }
    $before = $record->toArray();
    $result = $operation();
    $this->check(FALSE);
    if (array_keys(TransactionBoundary::stack($manager)) !== $stack || $record->toArray() !== $before) {
      throw new \LogicException('contact_callback_changed');
    }
    return $result;
  }

}
