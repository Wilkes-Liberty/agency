<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency_availability\Exception\AvailabilityRefusal;
use Drupal\agency_staff\Storage\TransactionBoundary;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;

/**
 * Idempotency rows for availability actions: one key is one user intent.
 */
final class IntentLedger {

  /**
   * The published idempotency key pattern.
   */
  public const KEY_PATTERN = '/^[A-Za-z0-9_.:-]{8,128}$/';

  public function __construct(private readonly Connection $database) {}

  /**
   * Runs one action in a root transaction; any failure writes nothing.
   *
   * @param callable(): array<string, mixed> $work
   *   The replay check, write, evidence and intent insert.
   *
   * @return array<string, mixed>
   *   The committed receipt.
   */
  public function transact(callable $work): array {
    if ($this->database->inTransaction()) {
      throw new AvailabilityRefusal('failed');
    }
    $transaction = $this->database->startTransaction();
    try {
      $receipt = $work();
      TransactionBoundary::commit($transaction);
      unset($transaction);
      return ['outcome' => 'committed', 'receipt' => $receipt];
    }
    catch (\Throwable $exception) {
      try {
        $transaction?->rollBack();
      }
      finally {
        unset($transaction);
      }
      if ($exception instanceof AvailabilityRefusal) {
        throw $exception;
      }
      throw new AvailabilityRefusal('failed');
    }
  }

  /**
   * Refuses tenant arguments, unknown fields, passed deadlines and bad keys.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   * @param list<string> $allowed
   *   Accepted field names besides not_after.
   * @param int $now
   *   The current instant.
   */
  public static function assertRequest(
    array $input,
    string $key,
    array $allowed,
    int $now,
  ): void {
    if (array_key_exists('tenant', $input)) {
      throw new AvailabilityRefusal('forbidden');
    }
    foreach (array_keys($input) as $field) {
      if ($field !== 'not_after' && !in_array($field, $allowed, TRUE)) {
        throw new AvailabilityRefusal('invalid');
      }
    }
    if (array_key_exists('not_after', $input)
      && (!is_int($input['not_after']) || $input['not_after'] <= $now)) {
      throw new AvailabilityRefusal('timeout');
    }
    if (!preg_match(self::KEY_PATTERN, $key)) {
      throw new AvailabilityRefusal('invalid');
    }
  }

  /**
   * Returns a valid UUID input field or refuses.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $field
   *   The field name.
   */
  public static function uuid(array $input, string $field): string {
    $value = $input[$field] ?? NULL;
    if (!is_string($value) || !Uuid::isValid($value)) {
      throw new AvailabilityRefusal('invalid');
    }
    return strtolower($value);
  }

  /**
   * Derives the intent row id from actor, action, target and key.
   */
  public static function intent(
    string $actor,
    string $action,
    string $context,
    string $key,
  ): string {
    return hash('sha256', json_encode(
      [$actor, $action, $context, $key],
      JSON_THROW_ON_ERROR,
    ));
  }

  /**
   * Hashes the canonical input after authorization.
   *
   * @param array<string, int|string> $semantic
   *   Canonical input.
   */
  public static function fingerprint(array $semantic): string {
    ksort($semantic);
    return hash('sha256', json_encode($semantic, JSON_THROW_ON_ERROR));
  }

  /**
   * Returns the stored receipt, NULL for a new intent, or refuses drift.
   *
   * @return array<string, mixed>|null
   *   Stored receipt.
   */
  public function replay(string $intent, string $hash): ?array {
    $row = $this->database->select('agency_availability_intent', 'i')
      ->fields('i')
      ->condition('id', $intent)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!hash_equals($row['payload_hash'], $hash)) {
      throw new AvailabilityRefusal('invalid');
    }
    return json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
  }

  /**
   * Stores the receipt in the caller's domain transaction.
   *
   * @param string $intent
   *   Intent row id.
   * @param string $hash
   *   Payload fingerprint.
   * @param array<string, mixed> $receipt
   *   Minimal receipt.
   */
  public function record(string $intent, string $hash, array $receipt): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Intents must share a domain transaction.');
    }
    $this->database->insert('agency_availability_intent')->fields([
      'id' => $intent,
      'payload_hash' => $hash,
      'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
    ])->execute();
  }

  /**
   * Locks one record row for the rest of the domain transaction.
   *
   * Returns FALSE when no row has that UUID.
   */
  public function lock(string $table, string $uuid): bool {
    $query = $this->database->select($table, 't')
      ->fields('t', ['id'])
      ->condition('uuid', $uuid);
    $query->forUpdate();
    return (bool) $query->execute()->fetchField();
  }

}
