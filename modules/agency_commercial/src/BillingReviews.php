<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Component\Uuid\Uuid;

/**
 * Serializes commercial review decisions without executing payments.
 *
 * Current identity, evidence facts, permissions and audit are adapters.
 * The append-only review is not a cached billable flag or a payment ledger.
 */
final class BillingReviews {

  /**
   * Constructs an explicit review table and current authority/evidence ports.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $table,
    private readonly string $lockPrefix,
    private readonly \Closure $authorize,
    private readonly \Closure $snapshot,
    private readonly \Closure $profileAccess,
    private readonly \Closure $reviewerEligible,
    private readonly \Closure $actorId,
    private readonly \Closure $evidence,
    private readonly ?SharedCommercialSequence $sequence = NULL,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)
      || !preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $lockPrefix)) {
      throw new \InvalidArgumentException('Invalid commercial review storage mapping.');
    }
  }

  /**
   * Commits an optimistic decision and its required evidence together.
   */
  public function review(int $profileId, int $opportunityId, string $token, int $expectedReview, string $decision, bool $signed, string $tax, string $po): void {
    if ($profileId < 1 || $opportunityId < 0 || ($decision === 'approve' && $opportunityId < 1) || $expectedReview < 0
      || !in_array($decision, ['approve', 'revoke'], TRUE)) {
      throw new \InvalidArgumentException('Choose a valid subject and approval or revocation.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->lock($profileId);
      ($this->authorize)(TRUE);
      $actor = ($this->actorId)();
      if (!is_int($actor) || $actor < 1) {
        throw new \LogicException('Current reviewer identity is unavailable.');
      }
      if ($decision === 'approve') {
        $snapshot = ($this->snapshot)($profileId, $opportunityId);
        if (!$signed || !is_string($snapshot['token'] ?? NULL)
          || !preg_match('/^[a-f0-9]{64}$/D', $token)
          || !hash_equals($snapshot['token'], $token)
          || !self::requirements($snapshot, $tax, $po)) {
          throw new \LogicException('Review current signed evidence and applicable tax and PO requirements.');
        }
      }
      else {
        // Evidence/policy outages cannot remove the ability to revoke access.
        ($this->profileAccess)($profileId);
        $token = $tax = $po = '';
      }
      $previous = $this->latest($profileId);
      if ((int) ($previous['id'] ?? 0) !== $expectedReview) {
        if ($previous && (int) $previous['reviewer'] === $actor
          && (int) $previous['opportunity_id'] === $opportunityId
          && $previous['decision'] === $decision && $previous['evidence_hash'] === $token
          && $previous['tax_review'] === $tax && $previous['po_review'] === $po) {
          IntakeTransaction::commit($transaction);
          return;
        }
        throw new \LogicException('A newer billing review exists. Reload before reviewing.');
      }
      $values = [
        'profile_id' => $profileId,
        'opportunity_id' => $opportunityId,
        'reviewer' => $actor,
        'decision' => $decision,
        'evidence_hash' => $token,
        'tax_review' => $tax,
        'po_review' => $po,
        'created' => time(),
      ];
      $id = $this->sequence !== NULL
        ? $this->sequence->insert($this->database, $this->table, $values)
        : $this->database->insert($this->table)->fields($values)->execute();
      ($this->evidence)($profileId, (int) $id, $decision, $token);
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Current review token under subject access, including policy outages.
   */
  public function reviewId(int $profileId): int {
    return $this->read($profileId, function () use ($profileId): int {
      ($this->profileAccess)($profileId);
      return (int) ($this->latest($profileId)['id'] ?? 0);
    });
  }

  /**
   * Current permission-filtered snapshot under the approval lock protocol.
   */
  public function inspect(int $profileId, int $opportunityId): array {
    return $this->read($profileId, fn(): array => ($this->snapshot)($profileId, $opportunityId));
  }

  /**
   * Rechecks the latest approval, current evidence and current reviewer.
   */
  public function status(int $profileId): bool {
    return $this->read($profileId, function () use ($profileId): bool {
      $result = FALSE;
      try {
        $review = $this->latest($profileId);
        if ($review && $review['decision'] === 'approve') {
          $snapshot = ($this->snapshot)($profileId, (int) $review['opportunity_id']);
          $latest = $this->latest($profileId);
          $result = $latest && $latest['id'] === $review['id'] && $this->isCurrent($review, $snapshot);
        }
      }
      catch (\LogicException | \InvalidArgumentException) {
        // Policy refusal leaves the status false; subject access still follows.
      }
      // Preserve evidence lock order while checking access on every result.
      // Subject denial must propagate even when no review or policy exists.
      ($this->profileAccess)($profileId);
      return $result;
    });
  }

  /**
   * Binds exact current approval to private instruction facts in caller scope.
   *
   * The source returns facts plus separately authorized tax_present/po_present.
   * Facts retain their existing serialized shape; presence is never appended.
   */
  public function instructionEvidence(int $profileId, int $opportunityId, int $expectedReview, bool $operator, \Closure $source): array {
    $this->lock($profileId);
    if ($operator) {
      ($this->authorize)(FALSE);
    }
    $review = $this->latest($profileId);
    if (!$review || $review['decision'] !== 'approve' || (int) $review['id'] !== $expectedReview
      || (int) $review['opportunity_id'] !== $opportunityId) {
      throw new \LogicException('Current approval for this opportunity is required.');
    }
    $projection = $source($profileId, $opportunityId, $operator);
    if ($operator) {
      ($this->snapshot)($profileId, $opportunityId);
    }
    if (!$this->currentProjection($review, $projection)) {
      throw new \LogicException('Commercial review is no longer current.');
    }
    return $projection['facts'] + ['review' => $review];
  }

  /**
   * Rechecks collection without impersonating the stored operator reviewer.
   *
   * Subject lookup returns the uniquely resolved profile ID or zero. Source
   * projection includes current profile_uuid and canonical account_number.
   */
  public function collection(string $profileUuid, string $accountNumber, \Closure $subject, \Closure $source): string {
    if (!Uuid::isValid($profileUuid)
      || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $accountNumber)) {
      return 'deny';
    }
    try {
      return $this->transaction(function () use ($profileUuid, $accountNumber, $subject, $source): string {
        $profileId = $subject($profileUuid);
        if (!is_int($profileId) || $profileId < 1) {
          return 'deny';
        }
        $this->lock($profileId);
        $review = $this->latest($profileId);
        if (!$review || $review['decision'] !== 'approve') {
          return 'deny';
        }
        $projection = $source($profileId, (int) $review['opportunity_id']);
        $facts = $projection['facts'] ?? [];
        if (($facts['profile_uuid'] ?? NULL) !== $profileUuid
          || !is_string($facts['account_number'] ?? NULL)
          || mb_strtoupper($facts['account_number']) !== mb_strtoupper($accountNumber)
          || !$this->currentProjection($review, $projection)) {
          return 'deny';
        }
        return 'allow';
      });
    }
    catch (\LogicException | \InvalidArgumentException) {
      return 'deny';
    }
    catch (\Throwable) {
      return 'unavailable';
    }
  }

  /**
   * Combines evidence and current permitted presence without changing facts.
   */
  private function currentProjection(array $review, array $projection): bool {
    return is_array($projection['facts'] ?? NULL)
      && $this->isCurrent($review, array_replace($projection['facts'], [
        'tax_present' => $projection['tax_present'] ?? NULL,
        'po_present' => $projection['po_present'] ?? NULL,
      ]));
  }

  /**
   * Holds current authorization under the lock and finishes before returning.
   */
  private function read(int $profileId, \Closure $operation): mixed {
    return $this->transaction(function () use ($profileId, $operation): mixed {
      $this->lock($profileId);
      ($this->authorize)(FALSE);
      return $operation();
    });
  }

  /**
   * Completes the owned scope before any caller can observe a result.
   */
  private function transaction(\Closure $operation): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $result = $operation();
      IntakeTransaction::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Reads the current append-only receipt for an already-authorized caller.
   *
   * @return array<string, mixed>|false
   *   Latest stored review, never an authorization grant by itself.
   */
  public function latest(int $profileId): array|false {
    return $this->database->select($this->table, 'r')->fields('r')
      ->condition('profile_id', $profileId)->orderBy('id', 'DESC')->range(0, 1)
      ->execute()->fetchAssoc();
  }

  /**
   * Rechecks approval, current reviewer, exact evidence and conditional facts.
   */
  public function isCurrent(array $review, array $snapshot): bool {
    return ($review['decision'] ?? NULL) === 'approve'
      && is_string($review['evidence_hash'] ?? NULL)
      && preg_match('/^[a-f0-9]{64}$/D', $review['evidence_hash'])
      && is_string($snapshot['token'] ?? NULL)
      && hash_equals($review['evidence_hash'], $snapshot['token'])
      && (($this->reviewerEligible)((int) ($review['reviewer'] ?? 0)))
      && self::requirements($snapshot, (string) ($review['tax_review'] ?? ''), (string) ($review['po_review'] ?? ''));
  }

  /**
   * Applicability is an operator decision; neither field is always required.
   */
  public static function requirements(array $snapshot, string $tax, string $po): bool {
    return ($tax === 'not_applicable' || $tax === 'provided' && ($snapshot['tax_present'] ?? NULL) === TRUE)
      && ($po === 'not_applicable' || $po === 'provided' && ($snapshot['po_present'] ?? NULL) === TRUE);
  }

  /**
   * Serializes every opportunity review for one subject on the connection.
   */
  public function lock(int $profileId): void {
    if (!$this->database->inTransaction() || $profileId < 1) {
      throw new \LogicException('Commercial review locking requires a transaction and subject.');
    }
    if ($this->database->driver() !== 'pgsql') {
      throw new \LogicException('Commercial review serialization requires PostgreSQL.');
    }
    $this->database->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [
      ':key' => $this->lockPrefix . $profileId,
    ]);
  }

}
