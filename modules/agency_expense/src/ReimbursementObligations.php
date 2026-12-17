<?php

declare(strict_types=1);

namespace Drupal\agency_expense;

use Drupal\agency_expense\Entity\Expense;
use Drupal\agency_expense\Exception\ExpenseRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reimbursement obligations queued for the payment engine, and outcomes.
 *
 * This package sends no payment request. An installation's payment-engine
 * adapter reads pending obligations and reports a normalized outcome.
 * That outcome is the only way an expense becomes reimbursed.
 */
final class ReimbursementObligations {

  /**
   * Actor recorded for payment outcomes; no account acted.
   */
  private const ENGINE_ACTOR = 'payment_engine';

  /**
   * Normalized outcome states. Only settled reimburses the expense.
   */
  public const OUTCOME_STATES = ['settled', 'refused', 'failed'];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ExpenseOutbox $outbox,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly TransactionCommitter $committer,
  ) {}

  /**
   * Queues one obligation inside the requestReimbursement transaction.
   *
   * @param \Drupal\agency_expense\Entity\Expense $expense
   *   The saved reimbursement_requested revision.
   *
   * @return string
   *   The obligation id.
   */
  public function open(Expense $expense): string {
    if (!$this->database->inTransaction()
      || $expense->get('status')->value !== 'reimbursement_requested') {
      throw new \LogicException('An obligation needs a requested expense.');
    }
    $id = $this->uuid->generate();
    $this->database->insert('agency_expense_obligation')->fields([
      'id' => $id,
      'expense_uuid' => $expense->uuid(),
      'expense_revision' => (int) $expense->getRevisionId(),
      'amount' => (string) $expense->get('amount')->value,
      'recorded' => $this->time->getCurrentTime(),
      'outcome_id' => NULL,
      'outcome_recorded' => NULL,
      'outcome_receipt' => NULL,
    ])->execute();
    return $id;
  }

  /**
   * Lists obligations that have no outcome yet, oldest first.
   *
   * @param int $limit
   *   Maximum rows, from 1 to 100.
   *
   * @return list<array{obligation_id: string, expense_id: string, amount: string, recorded: int}>
   *   Obligation id, expense id, amount and queue time.
   */
  public function pending(int $limit = 20): array {
    $rows = $this->database->select('agency_expense_obligation', 'o')
      ->fields('o', ['id', 'expense_uuid', 'amount', 'recorded'])
      ->isNull('outcome_recorded')
      ->orderBy('recorded')
      ->orderBy('id')
      ->range(0, max(1, min(100, $limit)))
      ->execute();
    $result = [];
    foreach ($rows as $row) {
      $result[] = [
        'obligation_id' => (string) $row->id,
        'expense_id' => (string) $row->expense_uuid,
        'amount' => (string) $row->amount,
        'recorded' => (int) $row->recorded,
      ];
    }
    return $result;
  }

  /**
   * Records a normalized payment outcome on its obligation.
   *
   * A settled outcome makes the expense reimbursed. A refused or failed
   * outcome is kept on the obligation, closes it and leaves the expense
   * reimbursement_requested. The same outcome id and state return the
   * original receipt with no second revision or event. Any other outcome
   * for an obligation that already has one is a collision.
   *
   * @param array<string, mixed> $outcome
   *   Exactly obligation_id (UUID), outcome_id (engine key) and state
   *   (settled, refused or failed).
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function recordOutcome(array $outcome): array {
    $keys = array_keys($outcome);
    sort($keys);
    if ($keys !== ['obligation_id', 'outcome_id', 'state']
      || !is_string($outcome['obligation_id'])
      || !Uuid::isValid($outcome['obligation_id'])
      || !is_string($outcome['outcome_id'])
      || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{7,127}$/D', $outcome['outcome_id'])
      || !in_array($outcome['state'], self::OUTCOME_STATES, TRUE)) {
      throw new ExpenseRefusal('invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select('agency_expense_obligation', 'o')
        ->fields('o')
        ->condition('id', $outcome['obligation_id']);
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if (!$row) {
        throw new ExpenseRefusal('not_found');
      }
      if ($row['outcome_id'] !== NULL) {
        if (!hash_equals((string) $row['outcome_id'], $outcome['outcome_id'])
          // Rows written before outcome states were stored were settled.
          || ($row['outcome_state'] ?? 'settled') !== $outcome['state']) {
          throw new ExpenseRefusal('collision');
        }
        $receipt = json_decode(
          (string) $row['outcome_receipt'],
          TRUE,
          16,
          JSON_THROW_ON_ERROR,
        );
        $this->committer->commit($transaction);
        unset($transaction);
        return ['outcome' => 'committed', 'receipt' => $receipt];
      }
      $expense = $this->requestedExpense($row);
      $state = 'reimbursement_requested';
      if ($outcome['state'] === 'settled') {
        $state = 'reimbursed';
        $expense->setNewRevision(TRUE);
        $expense->set('status', $state);
        $expense->set('revision_created', $this->time->getCurrentTime());
        $expense->save();
      }
      $revision = (int) $expense->getRevisionId();
      $now = $this->time->getCurrentTime();
      $receipt = [
        'id' => $this->outbox->recordRequired(
          $expense->uuid(),
          hash('sha256', self::ENGINE_ACTOR),
          $state,
          $revision,
          'recordPaymentOutcome',
        ),
        'expense_id' => $expense->uuid(),
        'revision_id' => $revision,
        'obligation_id' => $outcome['obligation_id'],
        'outcome_state' => $outcome['state'],
        'effective_at' => $now,
        'state' => $state,
      ];
      $this->database->update('agency_expense_obligation')->fields([
        'outcome_id' => $outcome['outcome_id'],
        'outcome_state' => $outcome['state'],
        'outcome_recorded' => $now,
        'outcome_receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
      ])->condition('id', $outcome['obligation_id'])->execute();
      $this->committer->commit($transaction);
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
      $this->entities->getStorage('agency_expense')->resetCache();
      if ($exception instanceof ExpenseRefusal) {
        throw $exception;
      }
      throw new ExpenseRefusal('failed');
    }
  }

  /**
   * Loads the obligation's expense; it must still be the requested revision.
   *
   * @param array<string, mixed> $row
   *   Locked obligation row.
   */
  private function requestedExpense(array $row): Expense {
    $query = $this->database->select('agency_expense', 'e')
      ->fields('e', ['id'])
      ->condition('uuid', $row['expense_uuid']);
    $query->forUpdate();
    $id = $query->execute()->fetchField();
    $storage = $this->entities->getStorage('agency_expense');
    $expense = $id === FALSE ? NULL : $storage->loadUnchanged((int) $id);
    if (!$expense instanceof Expense) {
      throw new ExpenseRefusal('not_found');
    }
    if ($expense->get('status')->value !== 'reimbursement_requested'
      || (int) $expense->getRevisionId() !== (int) $row['expense_revision']) {
      throw new ExpenseRefusal('conflict');
    }
    return $expense;
  }

}
