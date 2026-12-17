<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency_staff\Storage\TransactionBoundary;
use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;

/**
 * Durable minimized availability intents; Audit Chain owns chain integrity.
 */
final class AvailabilityOutbox {

  /**
   * Evidence fields allowed in availability metadata.
   */
  private const FIELDS = [
    'event_id',
    'entity_type',
    'entity_uuid',
    'operation',
    'actor_hash',
    'state',
    'effective_at',
  ];

  /**
   * Each action, the type it writes and the state it records.
   */
  private const OPERATIONS = [
    'offerAvailability' => ['agency_availability', 'offered'],
    'withdrawAvailability' => ['agency_availability', 'withdrawn'],
    'placeHold' => ['agency_availability_hold', 'placed'],
    'releaseHold' => ['agency_availability_hold', 'released'],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly AuditChainLoggerInterface $logger,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Records required evidence inside the domain transaction or throws.
   *
   * @param string $operation
   *   The action id.
   * @param string $entity
   *   The written record's UUID.
   * @param string $actorHash
   *   SHA-256 of the actor.
   *
   * @return string
   *   The event UUID.
   */
  public function recordRequired(
    string $operation,
    string $entity,
    string $actorHash,
  ): string {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Evidence must share a domain transaction.');
    }
    if (!isset(self::OPERATIONS[$operation])
      || !preg_match('/^[a-f0-9]{64}$/', $actorHash)
      || !preg_match('/^[a-f0-9-]{36}$/', $entity)) {
      throw new \InvalidArgumentException('Invalid evidence metadata.');
    }
    [$type, $state] = self::OPERATIONS[$operation];
    $id = $this->uuid->generate();
    $now = $this->time->getCurrentTime();
    $metadata = [
      'event_id' => $id,
      'entity_type' => $type,
      'entity_uuid' => $entity,
      'operation' => $operation,
      'actor_hash' => $actorHash,
      'state' => $state,
      'effective_at' => $now,
    ];
    $this->assertMinimized($metadata);
    $this->database->insert('agency_availability_outbox')->fields([
      'id' => $id,
      'entity_uuid' => $entity,
      'operation' => $operation,
      'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
      'recorded' => $now,
      'delivered' => NULL,
      'attempts' => 0,
    ])->execute();
    return $id;
  }

  /**
   * Delivers queued rows through Audit Chain's public logKeyed() contract.
   *
   * @param int $limit
   *   Maximum rows to claim.
   *
   * @return int
   *   Delivered count.
   */
  public function drain(int $limit = 20): int {
    if ($this->database->inTransaction()) {
      throw new \LogicException(
        'Drain only after the domain transaction commits.',
      );
    }
    $delivered = 0;
    for ($i = 0; $i < max(0, min(1000, $limit)); $i++) {
      $transaction = $this->database->startTransaction();
      try {
        $claim = $this->database->select('agency_availability_outbox', 'o')
          ->fields('o')
          ->isNull('delivered')
          ->orderBy('recorded')
          ->orderBy('id')
          ->range(0, 1);
        $claim->forUpdate();
        $row = $claim->execute()->fetchAssoc();
        if (!$row) {
          TransactionBoundary::commit($transaction);
          unset($transaction);
          break;
        }
        $this->database->update('agency_availability_outbox')
          ->expression('attempts', 'attempts + 1')
          ->condition('id', $row['id'])
          ->execute();
        $append = $this->database->startTransaction();
        try {
          $this->logger->logKeyed(
            'agency_availability',
            $row['operation'],
            json_decode($row['metadata'], TRUE, 32, JSON_THROW_ON_ERROR),
          );
          $this->database->update('agency_availability_outbox')->fields([
            'delivered' => $this->time->getCurrentTime(),
          ])->condition('id', $row['id'])->execute();
          TransactionBoundary::commit($append);
          unset($append);
        }
        catch (\Throwable) {
          try {
            $append?->rollBack();
          }
          finally {
            unset($append);
          }
          TransactionBoundary::commit($transaction);
          unset($transaction);
          break;
        }
        TransactionBoundary::commit($transaction);
        unset($transaction);
        $delivered++;
      }
      catch (\Throwable) {
        try {
          $transaction?->rollBack();
        }
        finally {
          unset($transaction);
        }
        break;
      }
    }
    return $delivered;
  }

  /**
   * Refuses metadata that names a field outside the allowlist.
   *
   * @param array<string, mixed> $metadata
   *   Candidate evidence.
   */
  private function assertMinimized(array $metadata): void {
    foreach (array_keys($metadata) as $field) {
      if (!in_array($field, self::FIELDS, TRUE)) {
        throw new \InvalidArgumentException('Invalid evidence metadata.');
      }
    }
  }

}
