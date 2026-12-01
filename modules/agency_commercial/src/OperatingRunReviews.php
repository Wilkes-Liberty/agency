<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Operator disposition of recommendations, separate from business approval.
 */
final class OperatingRunReviews {

  /**
   * Constructs an explicitly authorized, mapped review store.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by the queue and required evidence.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Current review clock.
   * @param string $table
   *   Queue table isolated to the installation's authorized review population.
   * @param \Closure $actor
   *   Current authorized operator ID, or throws on denied review access.
   * @param \Closure $lockReview
   *   Existing transaction-scoped writer exclusion for the run ID. The store
   *   additionally locks the run row before reading its current disposition.
   * @param \Closure $evidence
   *   Required transactional evidence receiving ID, decision and result hash.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly string $table,
    private readonly \Closure $actor,
    private readonly \Closure $lockReview,
    private readonly \Closure $evidence,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('Invalid operating review mapping.');
    }
  }

  /**
   * Returns a bounded overview without model text or credential material.
   */
  public function listing(): array {
    $this->identity();
    return $this->database->select($this->table, 'r')->fields('r', [
      'id', 'routine', 'seat', 'scheduled_at', 'status', 'attempts',
      'failure_code', 'review_status', 'changed', 'finished_at', 'reviewed_at', 'lease_until',
    ])->orderBy('scheduled_at', 'DESC')->orderBy('id', 'DESC')->range(0, 100)->execute()->fetchAll((enum_exists(FetchAs::class) ? FetchAs::Associative : \PDO::FETCH_ASSOC));
  }

  /**
   * Keeps successful execution visible even after failed or skipped work.
   */
  public function lastSuccess(): array {
    $this->identity();
    $query = $this->database->select($this->table, 'r')->fields('r', ['routine']);
    $query->addExpression('MAX(finished_at)', 'last_success');
    return $query->condition('status', 'succeeded')->groupBy('routine')->execute()->fetchAllKeyed();
  }

  /**
   * Returns one run without its claimant credential or lease verifier.
   */
  public function get(int $id): array {
    $this->identity();
    $row = $this->database->select($this->table, 'r')->fields('r', [
      'id', 'routine', 'seat', 'scheduled_at', 'status', 'attempts',
      'failure_code', 'review_status', 'changed', 'finished_at', 'reviewed_at', 'draft', 'result_hash', 'reviewer',
    ])->condition('id', $id)->execute()->fetchAssoc();
    if (!$row) {
      throw new NotFoundHttpException();
    }
    return $row;
  }

  /**
   * Records an immutable disposition of the exact draft the operator read.
   */
  public function decide(int $id, string $hash, string $decision): void {
    $actor = $this->identity();
    if (!in_array($decision, ['reviewed', 'dismissed'], TRUE)) {
      throw new \InvalidArgumentException('Choose a review disposition.');
    }
    $transaction = $this->database->startTransaction();
    try {
      ($this->lockReview)($id);
      $query = $this->database->select($this->table, 'r')->fields('r')
        ->condition('id', $id);
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if ($this->identity() !== $actor) {
        throw new AccessDeniedHttpException('Review authority changed.');
      }
      if (!$row) {
        throw new NotFoundHttpException();
      }
      if ($row['status'] !== 'succeeded' || !$hash || !hash_equals($row['result_hash'], $hash)) {
        throw new \LogicException('Review the current completed draft.');
      }
      if ($row['review_status'] === $decision && (int) $row['reviewer'] === $actor) {
        IntakeTransaction::commit($transaction);
        return;
      }
      if ($row['review_status'] !== 'pending') {
        throw new \LogicException('This draft already has a review decision.');
      }
      $now = $this->time->getCurrentTime();
      $this->database->update($this->table)->fields([
        'review_status' => $decision,
        'reviewer' => $actor,
        'reviewed_at' => $now,
        'changed' => $now,
      ])->condition('id', $id)->execute();
      ($this->evidence)($id, $decision, $hash);
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Requires the current adapter-authorized operator, never a submitted ID.
   */
  private function identity(): int {
    $actor = ($this->actor)();
    if (!is_int($actor) || $actor < 1) {
      throw new AccessDeniedHttpException('An authorized reviewer is required.');
    }
    return $actor;
  }

}
