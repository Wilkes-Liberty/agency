<?php

declare(strict_types=1);

namespace Drupal\agency_roster;

use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;

/**
 * Durable minimized roster intents; Audit Chain owns chain integrity.
 */
final class RosterOutbox {

  /**
   * Evidence fields allowed in roster metadata, from the ontology.
   */
  private const FIELDS = [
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
   * Operations that may be queued, with the state each one records.
   *
   * The offboarding handoff is an intent for personnel offboarding. No
   * Agency code here performs offboarding or changes access.
   */
  public const OPERATIONS = [
    'joinRoster' => 'active',
    'pauseParticipation' => 'paused',
    'resumeParticipation' => 'active',
    'departRoster' => 'departed',
    'offboardingHandoff' => 'departed',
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
   *   One of the allowlisted operations.
   * @param string $participation
   *   The participation UUID.
   * @param int $revision
   *   The revision the transition appended.
   * @param string $actorHash
   *   SHA-256 of the coordinator actor.
   * @param int $effectiveAt
   *   When the transition took effect.
   *
   * @return string
   *   The event UUID.
   */
  public function recordRequired(
    string $operation,
    string $participation,
    int $revision,
    string $actorHash,
    int $effectiveAt,
  ): string {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Evidence must share a domain transaction.');
    }
    if (!isset(self::OPERATIONS[$operation])
      || $revision < 1
      || $effectiveAt < 1
      || !preg_match('/^[a-f0-9]{64}$/', $actorHash)
      || !preg_match('/^[a-f0-9-]{36}$/', $participation)) {
      throw new \InvalidArgumentException('Invalid evidence metadata.');
    }
    $id = $this->uuid->generate();
    $metadata = [
      'event_id' => $id,
      'entity_type' => 'agency_roster_participation',
      'entity_uuid' => $participation,
      'revision_id' => $revision,
      'operation' => $operation,
      'actor_hash' => $actorHash,
      'state' => self::OPERATIONS[$operation],
      'effective_at' => $effectiveAt,
    ];
    $this->assertMinimized($metadata);
    $this->database->insert('agency_roster_outbox')->fields([
      'id' => $id,
      'entity_uuid' => $participation,
      'operation' => $operation,
      'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
      'recorded' => $this->time->getCurrentTime(),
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
    $committer = new TransactionCommitter();
    for ($i = 0; $i < max(0, min(1000, $limit)); $i++) {
      $transaction = $this->database->startTransaction();
      try {
        $claim = $this->database->select('agency_roster_outbox', 'o')
          ->fields('o')
          ->isNull('delivered')
          ->orderBy('recorded')
          ->orderBy('id')
          ->range(0, 1);
        $claim->forUpdate();
        $row = $claim->execute()->fetchAssoc();
        if (!$row) {
          $committer->commit($transaction);
          unset($transaction);
          break;
        }
        $this->database->update('agency_roster_outbox')
          ->expression('attempts', 'attempts + 1')
          ->condition('id', $row['id'])
          ->execute();
        $append = $this->database->startTransaction();
        try {
          $this->logger->logKeyed(
            'agency_roster',
            $row['operation'],
            json_decode($row['metadata'], TRUE, 32, JSON_THROW_ON_ERROR),
          );
          $this->database->update('agency_roster_outbox')->fields([
            'delivered' => $this->time->getCurrentTime(),
          ])->condition('id', $row['id'])->execute();
          $committer->commit($append);
          unset($append);
        }
        catch (\Throwable) {
          try {
            $append?->rollBack();
          }
          finally {
            unset($append);
          }
          $committer->commit($transaction);
          unset($transaction);
          break;
        }
        $committer->commit($transaction);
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
