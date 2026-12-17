<?php

declare(strict_types=1);

namespace Drupal\agency_expense;

use Drupal\agency_expense\Authority\ExpenseAssignmentAuthorityInterface;
use Drupal\agency_expense\Entity\Expense;
use Drupal\agency_expense\Exception\ExpenseRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\user\UserInterface;

/**
 * Attach, submit, approve, reject and request reimbursement for one expense.
 *
 * No method here marks an expense reimbursed. Only a normalized payment
 * outcome does, through ReimbursementObligations.
 */
final class ExpenseLifecycle {

  use ExpenseCommandSupport;

  /**
   * Local grant for reviewers. It does not grant engagement authority.
   */
  public const REVIEW_PERMISSION = 'review agency expenses';

  /**
   * Grant, source state, target state and accepted fields per action.
   */
  private const ACTIONS = [
    'attachAssignment' => [
      RecordExpense::PERMISSION,
      'drafted',
      'drafted',
      ['assignment_uuid'],
    ],
    'submitExpense' => [
      RecordExpense::PERMISSION,
      'drafted',
      'submitted',
      ['receipt_reference'],
    ],
    'approveExpense' => [
      self::REVIEW_PERMISSION,
      'submitted',
      'approved',
      [],
    ],
    'rejectExpense' => [
      self::REVIEW_PERMISSION,
      'submitted',
      'rejected',
      ['reason'],
    ],
    'requestReimbursement' => [
      self::REVIEW_PERMISSION,
      'approved',
      'reimbursement_requested',
      [],
    ],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
    private readonly ExpenseOutbox $outbox,
    private readonly ReimbursementObligations $obligations,
    private readonly TimeInterface $time,
    private readonly TransactionCommitter $committer,
    private readonly ExpenseAssignmentAuthorityInterface $authority,
  ) {}

  /**
   * Attaches an assignment to the principal's own drafted expense.
   *
   * For expenses recorded before an assignment was required. The expense
   * must have none, and the owner must hold the assignment now.
   *
   * @param array<string, mixed> $input
   *   expense_uuid, revision_id and assignment_uuid required. Optional
   *   not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function attachAssignment(array $input, string $key): array {
    return $this->transition('attachAssignment', $input, $key);
  }

  /**
   * Submits the principal's own drafted expense.
   *
   * @param array<string, mixed> $input
   *   expense_uuid and revision_id required. Optional receipt_reference
   *   (a File Gate object UUID, never file bytes) and not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function submit(array $input, string $key): array {
    return $this->transition('submitExpense', $input, $key);
  }

  /**
   * Approves a submitted expense. Approval moves no money.
   *
   * @param array<string, mixed> $input
   *   expense_uuid and revision_id required. Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function approve(array $input, string $key): array {
    return $this->transition('approveExpense', $input, $key);
  }

  /**
   * Rejects a submitted expense with a reason.
   *
   * @param array<string, mixed> $input
   *   expense_uuid, revision_id and reason required. Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function reject(array $input, string $key): array {
    return $this->transition('rejectExpense', $input, $key);
  }

  /**
   * Hands an approved expense to the payment engine as an obligation.
   *
   * @param array<string, mixed> $input
   *   expense_uuid and revision_id required. Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt, with the obligation id.
   */
  public function requestReimbursement(array $input, string $key): array {
    return $this->transition('requestReimbursement', $input, $key);
  }

  /**
   * Runs one action: deny paths, criteria, replay, write and evidence.
   *
   * @param string $operation
   *   Action id.
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  private function transition(string $operation, array $input, string $key): array {
    [$permission, $from, $to, $extra] = self::ACTIONS[$operation];
    $this->assertRequest(
      $input,
      $key,
      array_merge(['expense_uuid', 'revision_id'], $extra),
    );
    $account = $this->principal($permission);
    $actor = $this->actorHash($account);
    $semantic = $this->semantic($operation, $input);
    $intent = $this->intentId(
      $actor,
      $operation,
      (string) $semantic['expense_uuid'],
      $key,
    );
    $hash = $this->fingerprint($semantic);
    $transaction = $this->database->startTransaction();
    try {
      $expense = $this->lockedExpense((string) $semantic['expense_uuid']);
      if ($operation === 'attachAssignment') {
        $this->assertAttachable($expense, $account, (string) $semantic['assignment_uuid']);
      }
      elseif ($permission === RecordExpense::PERMISSION) {
        $this->assertOwnActiveAssignment($expense, $account);
      }
      else {
        $this->assertReviewer($expense, $account);
      }
      $replay = $this->storedReceipt($intent, $hash);
      if ($replay !== NULL) {
        $this->committer->commit($transaction);
        unset($transaction);
        return ['outcome' => 'committed', 'receipt' => $replay];
      }
      // An attached assignment is never replaced. The expense row is
      // locked, so a concurrent attach sees the first one and is refused.
      if ($expense->get('status')->value !== $from
        || (int) $expense->getRevisionId() !== $semantic['revision_id']
        || ($operation === 'attachAssignment'
          && (string) $expense->get('assignment_uuid')->value !== '')) {
        throw new ExpenseRefusal('conflict');
      }
      $this->write($expense, $operation, $to, $semantic, $account);
      $revision = (int) $expense->getRevisionId();
      $receipt = [
        'id' => $this->outbox->recordRequired(
          $expense->uuid(),
          $actor,
          $to,
          $revision,
          $operation,
        ),
        'expense_id' => $expense->uuid(),
        'revision_id' => $revision,
        'effective_at' => $this->time->getCurrentTime(),
        'state' => $to,
      ];
      if ($operation === 'requestReimbursement') {
        $receipt['obligation_id'] = $this->obligations->open($expense);
      }
      $this->storeReceipt($intent, $hash, $receipt);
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
   * Validates the target, expected revision and action-specific fields.
   *
   * @param string $operation
   *   Action id.
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array<string, int|string>
   *   Canonical input.
   */
  private function semantic(string $operation, array $input): array {
    $uuid = $input['expense_uuid'] ?? NULL;
    $revision = $input['revision_id'] ?? NULL;
    if (!is_string($uuid) || !Uuid::isValid($uuid)
      || !is_int($revision) || $revision < 1) {
      throw new ExpenseRefusal('invalid');
    }
    $semantic = ['expense_uuid' => $uuid, 'revision_id' => $revision];
    if ($operation === 'attachAssignment') {
      $assignment = $input['assignment_uuid'] ?? NULL;
      if (!is_string($assignment) || !Uuid::isValid($assignment)) {
        throw new ExpenseRefusal('invalid');
      }
      $semantic['assignment_uuid'] = strtolower($assignment);
    }
    if (array_key_exists('receipt_reference', $input)) {
      $reference = $input['receipt_reference'];
      if (!is_string($reference) || !Uuid::isValid($reference)) {
        throw new ExpenseRefusal('invalid');
      }
      $semantic['receipt_reference'] = $reference;
    }
    if ($operation === 'rejectExpense') {
      $reason = $input['reason'] ?? NULL;
      if (!is_string($reason)
        || trim($reason) === ''
        || mb_strlen($reason) > 1000
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason)) {
        throw new ExpenseRefusal('invalid');
      }
      $semantic['reason'] = trim($reason);
    }
    return $semantic;
  }

  /**
   * Own records only, on an accepted, current assignment.
   */
  private function assertOwnActiveAssignment(
    Expense $expense,
    UserInterface $account,
  ): void {
    if ((int) $expense->get('owner_uid')->value !== (int) $account->id()) {
      throw new ExpenseRefusal('not_found');
    }
    $assignment = (string) $expense->get('assignment_uuid')->value;
    if ($assignment === ''
      || !$this->authority->holdsActiveAssignment($account, $assignment)) {
      throw new ExpenseRefusal('no_active_assignment');
    }
  }

  /**
   * Own expense, and an assignment the owner holds now.
   */
  private function assertAttachable(
    Expense $expense,
    UserInterface $account,
    string $assignment,
  ): void {
    if ((int) $expense->get('owner_uid')->value !== (int) $account->id()) {
      throw new ExpenseRefusal('not_found');
    }
    if (!$this->authority->holdsActiveAssignment($account, $assignment)) {
      throw new ExpenseRefusal('no_active_assignment');
    }
  }

  /**
   * Not the submitter, and a current reviewer of the expense's engagement.
   */
  private function assertReviewer(Expense $expense, UserInterface $account): void {
    $assignment = (string) $expense->get('assignment_uuid')->value;
    if ((int) $expense->get('owner_uid')->value === (int) $account->id()
      || ($assignment !== ''
        && $this->authority->isAssignedPerson($account, $assignment))) {
      throw new ExpenseRefusal('self_review_denied');
    }
    if ($assignment === ''
      || !$this->authority->reviewsEngagement($account, $assignment)) {
      throw new ExpenseRefusal('not_engagement_reviewer');
    }
  }

  /**
   * Saves the target state as a new revision; history is never rewritten.
   *
   * @param \Drupal\agency_expense\Entity\Expense $expense
   *   Locked current expense.
   * @param string $operation
   *   Action id.
   * @param string $to
   *   Target state.
   * @param array<string, int|string> $semantic
   *   Canonical input.
   * @param \Drupal\user\UserInterface $account
   *   Fresh principal.
   */
  private function write(
    Expense $expense,
    string $operation,
    string $to,
    array $semantic,
    UserInterface $account,
  ): void {
    $expense->setNewRevision(TRUE);
    $expense->set('status', $to);
    $expense->set('revision_created', $this->time->getCurrentTime());
    if ($operation === 'attachAssignment') {
      $expense->set('assignment_uuid', $semantic['assignment_uuid']);
    }
    if ($operation === 'submitExpense'
      && isset($semantic['receipt_reference'])) {
      $expense->set('receipt_reference', $semantic['receipt_reference']);
    }
    if ($operation === 'approveExpense' || $operation === 'rejectExpense') {
      $expense->set('reviewer_uid', (int) $account->id());
    }
    if ($operation === 'rejectExpense') {
      $expense->set('rejection_reason', $semantic['reason']);
    }
    $expense->save();
  }

}
