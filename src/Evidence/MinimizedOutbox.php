<?php

declare(strict_types=1);

namespace Drupal\agency\Evidence;

use Drupal\agency\Storage\TransactionScope;
use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;

/**
 * Durable minimized intents in a module-owned table; Audit Chain owns chains.
 *
 * Each owning module registers its own instance with its own table, so the
 * evidence write shares that module's domain transaction.
 */
final class MinimizedOutbox {

  /**
   * Evidence fields the ontology allows for Slice 5 actions.
   */
  public const FIELDS = [
    'event_id',
    'entity_type',
    'entity_uuid',
    'revision_id',
    'operation',
    'actor_hash',
    'state',
    'effective_at',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ?AuditChainLoggerInterface $logger,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly string $table,
    private readonly string $channel,
  ) {}

  /**
   * Whether the required evidence provider is installed.
   */
  public function available(): bool {
    return $this->logger !== NULL;
  }

  /**
   * Records required evidence inside the domain transaction or throws.
   *
   * @param string $entityType
   *   The Agency entity type id.
   * @param string $entityUuid
   *   The record UUID.
   * @param int|null $revisionId
   *   The written revision, or NULL for a non-revisionable record.
   * @param string $operation
   *   The ontology action id.
   * @param string $actorHash
   *   SHA-256 of the acting principal.
   * @param string $state
   *   The resulting state.
   * @param int|null $effectiveAt
   *   When the change took effect, if not now. Roster transitions record
   *   their declared effective date.
   *
   * @return string
   *   The event UUID.
   */
  public function recordRequired(
    string $entityType,
    string $entityUuid,
    ?int $revisionId,
    string $operation,
    string $actorHash,
    string $state,
    ?int $effectiveAt = NULL,
  ): string {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Evidence must share a domain transaction.');
    }
    if (!$this->available()) {
      throw new \LogicException('The evidence provider is unavailable.');
    }
    if (!preg_match('/^agency_[a-z_]{1,58}$/', $entityType)
      || !Uuid::isValid($entityUuid)
      || ($revisionId !== NULL && $revisionId < 1)
      || !preg_match('/^[a-z][A-Za-z]{1,63}$/', $operation)
      || !preg_match('/^[a-f0-9]{64}$/', $actorHash)
      || !preg_match('/^[a-z_]{1,32}$/', $state)
      || ($effectiveAt !== NULL && $effectiveAt < 1)) {
      throw new \InvalidArgumentException('Invalid evidence metadata.');
    }
    $id = $this->uuid->generate();
    $now = $this->time->getCurrentTime();
    $metadata = [
      'event_id' => $id,
      'entity_type' => $entityType,
      'entity_uuid' => $entityUuid,
      'revision_id' => $revisionId,
      'operation' => $operation,
      'actor_hash' => $actorHash,
      'state' => $state,
      'effective_at' => $effectiveAt ?? $now,
    ];
    if (array_keys($metadata) !== self::FIELDS) {
      throw new \InvalidArgumentException('Invalid evidence metadata.');
    }
    $this->database->insert($this->table)->fields([
      'id' => $id,
      'entity_uuid' => $entityUuid,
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
    if ($this->logger === NULL) {
      return 0;
    }
    $delivered = 0;
    for ($i = 0; $i < max(0, min(1000, $limit)); $i++) {
      $transaction = $this->database->startTransaction();
      try {
        $claim = $this->database->select($this->table, 'o')
          ->fields('o')
          ->isNull('delivered')
          ->orderBy('recorded')
          ->orderBy('id')
          ->range(0, 1);
        $claim->forUpdate();
        $row = $claim->execute()->fetchAssoc();
        if (!$row) {
          TransactionScope::commit($transaction);
          break;
        }
        $this->database->update($this->table)
          ->expression('attempts', 'attempts + 1')
          ->condition('id', $row['id'])
          ->execute();
        $append = $this->database->startTransaction();
        try {
          $this->logger->logKeyed(
            $this->channel,
            $row['operation'],
            json_decode($row['metadata'], TRUE, 32, JSON_THROW_ON_ERROR),
          );
          $this->database->update($this->table)->fields([
            'delivered' => $this->time->getCurrentTime(),
          ])->condition('id', $row['id'])->execute();
          TransactionScope::commit($append);
        }
        catch (\Throwable) {
          TransactionScope::rollBack($this->database, $append);
          $append = NULL;
          TransactionScope::commit($transaction);
          break;
        }
        TransactionScope::commit($transaction);
        $delivered++;
      }
      catch (\Throwable) {
        TransactionScope::rollBack($this->database, $transaction);
        $transaction = NULL;
        break;
      }
    }
    return $delivered;
  }

  /**
   * Returns the table definition each owning module declares in its schema.
   *
   * @param string $description
   *   Table description.
   *
   * @return array<string, mixed>
   *   A hook_schema() table definition.
   */
  public static function schema(string $description): array {
    return [
      'description' => $description,
      'fields' => [
        'id' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
        'entity_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'metadata' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
        'recorded' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'delivered' => ['type' => 'int', 'size' => 'big', 'not null' => FALSE],
        'attempts' => [
          'type' => 'int',
          'size' => 'big',
          'not null' => TRUE,
          'default' => 0,
        ],
      ],
      'primary key' => ['id'],
      'indexes' => [
        'queued' => ['delivered', 'recorded'],
        'entity' => ['entity_uuid'],
      ],
    ];
  }

  /**
   * Returns the idempotency table definition each owning module declares.
   *
   * @param string $description
   *   Table description.
   *
   * @return array<string, mixed>
   *   A hook_schema() table definition.
   */
  public static function intentSchema(string $description): array {
    return [
      'description' => $description,
      'fields' => [
        'id' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'payload_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'receipt' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ];
  }

}
