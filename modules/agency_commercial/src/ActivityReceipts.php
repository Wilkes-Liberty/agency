<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Transactional activity claims using the original-input receipt store.
 *
 * A provisional row stays inside the caller's command transaction. A unique
 * key serializes claimants on both supported database drivers. The
 * losing insertion rolls back only its savepoint before reading the winner.
 *
 * @internal
 */
final class ActivityReceipts {

  private const TABLE = 'agency_activity_request';

  /**
   * Independent insertion savepoint inside the command's transaction.
   */
  private readonly NativeCommandScope $insertion;

  public function __construct(private readonly Connection $database) {
    $this->insertion = new NativeCommandScope($database);
  }

  /**
   * Claims a new request or returns its locked existing original receipt.
   *
   * NULL means this caller inserted the provisional row and must complete it
   * before committing. Existing committed placeholders are corruption, not
   * permission for a caller to adopt another operation's incomplete claim.
   */
  public function claim(string $key, string $hash): ?array {
    $this->transaction();
    if (!preg_match('/^[a-f0-9]{64}$/D', $key) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
      throw new \InvalidArgumentException('activity_receipt_invalid');
    }
    try {
      $this->insertion->run(fn() => $this->database->insert(self::TABLE)->fields([
        'request_key' => $key,
        'input_hash' => $hash,
        'activity_id' => 0,
      ])->execute());
      return NULL;
    }
    catch (IntegrityConstraintViolationException $error) {
      $row = $this->read($key);
      if ($row === NULL) {
        throw $error;
      }
      if ($row['activity_id'] < 1) {
        throw new \LogicException('activity_receipt_incomplete', 0, $error);
      }
      if (!hash_equals($row['input_hash'], $hash)) {
        throw new \InvalidArgumentException('activity_request_payload_changed', 0, $error);
      }
      return $row;
    }
  }

  /**
   * Completes this command's provisional row without replacing any receipt.
   */
  public function complete(string $key, string $hash, int $id): void {
    $this->transaction();
    if ($id < 1 || $this->database->update(self::TABLE)->fields(['activity_id' => $id])
      ->condition('request_key', $key)->condition('input_hash', $hash)->condition('activity_id', 0)->execute() !== 1) {
      throw new \LogicException('activity_receipt_changed');
    }
    $this->assert($key, $hash, $id);
  }

  /**
   * Locks the selected receipt without invoking storage or provider callbacks.
   */
  public function read(string $key): ?array {
    $this->transaction();
    $query = $this->database->select(self::TABLE, 'r')->fields('r', ['request_key', 'input_hash', 'activity_id'])->condition('request_key', $key);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!is_string($row['input_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $row['input_hash'])) {
      throw new \LogicException('activity_receipt_invalid');
    }
    $row['activity_id'] = (int) $row['activity_id'];
    return $row;
  }

  /**
   * Verifies the original input and current receipt ownership before commit.
   */
  public function assert(string $key, string $hash, int $id): void {
    if ($this->read($key) !== ['request_key' => $key, 'input_hash' => $hash, 'activity_id' => $id]) {
      throw new \LogicException('activity_receipt_changed');
    }
  }

  /**
   * A provisional claim cannot be committed outside a caller-owned command.
   */
  private function transaction(): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('activity_receipt_transaction_required');
    }
  }

}
