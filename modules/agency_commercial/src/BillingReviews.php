<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;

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
    if ($profileId < 1 || $opportunityId < 1 || $expectedReview < 0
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
      $id = $this->database->insert($this->table)->fields([
        'profile_id' => $profileId,
        'opportunity_id' => $opportunityId,
        'reviewer' => $actor,
        'decision' => $decision,
        'evidence_hash' => $token,
        'tax_review' => $tax,
        'po_review' => $po,
        'created' => time(),
      ])->execute();
      ($this->evidence)($profileId, (int) $id, $decision, $token);
      IntakeTransaction::commit($transaction);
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
