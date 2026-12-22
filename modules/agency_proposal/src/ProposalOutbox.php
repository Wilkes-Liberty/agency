<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency\Storage\TransactionBoundary;
use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;

/**
 * Durable minimized proposal intents; Audit Chain owns chain integrity.
 */
final class ProposalOutbox {

  /**
   * Evidence fields allowed in proposal metadata.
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

  /**
   * Entity types whose writes may be evidenced here.
   */
  private const ENTITY_TYPES = [
    'agency_solicitation',
    'agency_proposal_response',
    'agency_proposal_submission',
  ];

  /**
   * States the evidence may name.
   */
  private const STATES = ['open', 'pursuing', 'declined', 'draft', 'submitted'];

  public function __construct(
    private readonly Connection $database,
    private readonly AuditChainLoggerInterface $logger,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly QueueFactory $queues,
  ) {}

  /**
   * Records required evidence inside the domain transaction or throws.
   *
   * @param string $entityType
   *   The written entity type.
   * @param string $entityUuid
   *   The written record UUID.
   * @param int|null $revisionId
   *   The appended revision, or NULL for a non-revisionable record.
   * @param string $operation
   *   The ontology action id.
   * @param string $actorHash
   *   SHA-256 of the acting principal.
   * @param string $state
   *   The resulting record state.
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
  ): string {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Evidence must share a domain transaction.');
    }
    if (!in_array($entityType, self::ENTITY_TYPES, TRUE)
      || !in_array($state, self::STATES, TRUE)
      || !preg_match('/^[A-Za-z]{1,64}$/', $operation)
      || !preg_match('/^[a-f0-9]{64}$/', $actorHash)
      || !preg_match('/^[a-f0-9-]{36}$/', $entityUuid)) {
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
      'effective_at' => $now,
    ];
    if (array_diff(array_keys($metadata), self::FIELDS) !== []) {
      throw new \InvalidArgumentException('Invalid evidence metadata.');
    }
    $this->database->insert('agency_proposal_outbox')->fields([
      'id' => $id,
      'entity_type' => $entityType,
      'entity_uuid' => $entityUuid,
      'operation' => $operation,
      'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
      'recorded' => $now,
      'delivered' => NULL,
      'attempts' => 0,
    ])->execute();
    $this->queues->get('agency_proposal_outbox')->createItem(['event_id' => $id]);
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
        $claim = $this->database->select('agency_proposal_outbox', 'o')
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
        $this->database->update('agency_proposal_outbox')
          ->expression('attempts', 'attempts + 1')
          ->condition('id', $row['id'])
          ->execute();
        $append = $this->database->startTransaction();
        try {
          $this->logger->logKeyed(
            'agency_proposal',
            $row['operation'],
            json_decode($row['metadata'], TRUE, 32, JSON_THROW_ON_ERROR),
          );
          $this->database->update('agency_proposal_outbox')->fields([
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

}
