<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Current-authority, durable retry and transaction owner for private time.
 */
final class TimeCommandSession {

  /**
   * Constructs a command boundary over explicitly installed storage.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared domain, evidence and retry connection.
   * @param string $receipts
   *   Trusted table: actor, operation, retry_key, digest and result columns.
   *   It must enforce unique actor/operation/retry_key combinations.
   * @param \Closure $serialize
   *   Holds the installed shared writer lock until root commit or rollback.
   *   Must throw on failure; no expiring or early-released locks.
   * @param \Closure $resetCaches
   *   Invalidates every affected entity cache after a failed owned scope.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $receipts,
    private readonly \Closure $serialize,
    private readonly \Closure $resetCaches,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $receipts)) {
      throw new \InvalidArgumentException('Invalid private time receipt mapping.');
    }
  }

  /**
   * Completes one command only after current authority and required evidence.
   *
   * Authorization runs under the shared writer lock before reading a retry;
   * it must check current actor, permission and operation-specific assignment
   * and return the authorized positive actor ID. Mutation must persist required
   * evidence on the same connection and return only its minimized receipt.
   * A caller-owned outer transaction remains provisional until its own commit.
   */
  public function run(string $operation, string $key, array $input, \Closure $authorize, \Closure $mutation): array {
    if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $operation)
      || !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key)) {
      throw new \InvalidArgumentException('Use a bounded operation and opaque retry key.');
    }
    $digest = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    $transaction = $this->database->startTransaction();
    try {
      ($this->serialize)();
      $actor = $authorize();
      if (!is_int($actor) || $actor < 1) {
        throw new AccessDeniedHttpException('Private time authority is unavailable.');
      }
      $prior = $this->database->select($this->receipts, 'c')->fields('c')
        ->condition('actor', $actor)->condition('operation', $operation)->condition('retry_key', $key)->execute()->fetchAssoc();
      if ($prior) {
        if (!hash_equals($prior['digest'], $digest)) {
          throw new ConflictHttpException('Retry key was already used with different input.');
        }
        $result = json_decode($prior['result'], TRUE, 16, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
          throw new \UnexpectedValueException('Invalid stored private time receipt.');
        }
      }
      else {
        $result = $mutation();
        if (!is_array($result)) {
          throw new \UnexpectedValueException('Invalid private time command result.');
        }
        $encoded = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 16);
        if (json_decode($encoded, TRUE, 16, JSON_THROW_ON_ERROR) !== $result) {
          throw new \UnexpectedValueException('Private time receipt cannot replay exactly.');
        }
        $this->database->insert($this->receipts)->fields([
          'actor' => $actor,
          'operation' => $operation,
          'retry_key' => $key,
          'digest' => $digest,
          'result' => $encoded,
        ])->execute();
      }
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      ($this->resetCaches)();
      throw $error;
    }
  }

}
