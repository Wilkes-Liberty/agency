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
 * Named recordExpense action: deny paths, criterion, replay and evidence.
 */
final class RecordExpense {

  use ExpenseCommandSupport;

  /**
   * Local grant held by an entitled principal for their own expenses.
   */
  public const PERMISSION = 'record agency expenses';

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
    private readonly ExpenseOutbox $outbox,
    private readonly TimeInterface $time,
    private readonly TransactionCommitter $committer,
    private readonly ExpenseAssignmentAuthorityInterface $authority,
  ) {}

  /**
   * Creates a drafted expense on the principal's own active assignment.
   *
   * Recording does not grant relationship, assignment or roster authority.
   *
   * @param array<string, mixed> $input
   *   Amount and assignment_uuid required. Optional category_uuid (a
   *   published term in the expense category vocabulary) and not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function record(array $input, string $key): array {
    $this->assertRequest(
      $input,
      $key,
      ['amount', 'assignment_uuid', 'category_uuid'],
    );
    $account = $this->principal(self::PERMISSION);
    $actor = $this->actorHash($account);
    $semantic = $this->semantic($input);
    $intent = $this->intentId($actor, 'recordExpense', '', $key);
    $hash = $this->fingerprint($semantic);
    $transaction = $this->database->startTransaction();
    try {
      if (!$this->authority->holdsActiveAssignment(
        $account,
        $semantic['assignment_uuid'],
      )) {
        throw new ExpenseRefusal('no_active_assignment');
      }
      $replay = $this->replay($intent, $hash, $account);
      if ($replay !== NULL) {
        $this->committer->commit($transaction);
        unset($transaction);
        return ['outcome' => 'committed', 'receipt' => $replay];
      }
      $expense = $this->write($semantic, $account);
      $revision = (int) $expense->getRevisionId();
      $event = $this->outbox->recordRequired(
        $expense->uuid(),
        $actor,
        'drafted',
        $revision,
        'recordExpense',
      );
      $receipt = [
        'id' => $event,
        'expense_id' => $expense->uuid(),
        'revision_id' => $revision,
        'effective_at' => $this->time->getCurrentTime(),
        'state' => 'drafted',
      ];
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
      if ($exception instanceof ExpenseRefusal) {
        throw $exception;
      }
      throw new ExpenseRefusal('failed');
    }
  }

  /**
   * Returns the drafted write payload after validation.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array{amount: string, assignment_uuid: string, category_uuid?: string}
   *   Canonical write input.
   */
  private function semantic(array $input): array {
    if (!array_key_exists('amount', $input)
      || !isset($input['assignment_uuid'])
      || !is_string($input['assignment_uuid'])
      || !Uuid::isValid($input['assignment_uuid'])) {
      throw new ExpenseRefusal('invalid');
    }
    $semantic = [
      'amount' => $this->amount($input['amount']),
      'assignment_uuid' => $input['assignment_uuid'],
    ];
    if (array_key_exists('category_uuid', $input)) {
      $semantic['category_uuid'] = $this->category($input['category_uuid']);
    }
    return $semantic;
  }

  /**
   * Accepts only a published term of the expense category vocabulary.
   *
   * @param mixed $value
   *   Caller term UUID.
   *
   * @return string
   *   The term UUID; the write stores the term reference.
   */
  private function category(mixed $value): string {
    if (!is_string($value) || !Uuid::isValid($value)
      || !$this->entities->hasDefinition('taxonomy_term')) {
      throw new ExpenseRefusal('invalid');
    }
    $terms = $this->entities->getStorage('taxonomy_term')
      ->loadByProperties([
        'uuid' => $value,
        'vid' => Expense::CATEGORY_VOCABULARY,
        'status' => 1,
      ]);
    if (count($terms) !== 1) {
      throw new ExpenseRefusal('invalid');
    }
    return $value;
  }

  /**
   * Canonicalizes a required positive decimal amount.
   *
   * @param mixed $value
   *   Caller amount.
   *
   * @return string
   *   Digit string with at most four fractional places.
   */
  private function amount(mixed $value): string {
    if (is_int($value)) {
      $raw = (string) $value;
    }
    elseif (is_string($value)) {
      $raw = $value;
    }
    else {
      throw new ExpenseRefusal('invalid');
    }
    if (!preg_match('/^\d{1,15}(\.\d{1,4})?$/', $raw)
      || preg_match('/^0+(\.0+)?$/', $raw)) {
      throw new ExpenseRefusal('invalid');
    }
    return $raw;
  }

  /**
   * Resolves a validated category UUID to its term id.
   */
  private function categoryId(string $uuid): int {
    $terms = $this->entities->getStorage('taxonomy_term')
      ->loadByProperties(['uuid' => $uuid]);
    $term = reset($terms);
    if ($term === FALSE) {
      throw new ExpenseRefusal('invalid');
    }
    return (int) $term->id();
  }

  /**
   * Replays a matching receipt for the same owner, or refuses drift.
   *
   * @param string $intent
   *   Intent row id.
   * @param string $hash
   *   Payload fingerprint.
   * @param \Drupal\user\UserInterface $account
   *   Fresh principal.
   *
   * @return array<string, mixed>|null
   *   Stored receipt, or NULL when this is a new intent.
   */
  private function replay(
    string $intent,
    string $hash,
    UserInterface $account,
  ): ?array {
    $receipt = $this->storedReceipt($intent, $hash);
    if ($receipt === NULL) {
      return NULL;
    }
    $loaded = $this->entities->getStorage('agency_expense')
      ->loadByProperties(['uuid' => $receipt['expense_id']]);
    $expense = $loaded ? reset($loaded) : NULL;
    if (!$expense instanceof Expense
      || (int) $expense->get('owner_uid')->value !== (int) $account->id()) {
      throw new ExpenseRefusal('not_found');
    }
    return $receipt;
  }

  /**
   * Writes a new drafted expense.
   *
   * @param array{amount: string, assignment_uuid: string, category_uuid?: string} $semantic
   *   Canonical write input.
   * @param \Drupal\user\UserInterface $account
   *   Fresh principal.
   *
   * @return \Drupal\agency_expense\Entity\Expense
   *   The saved record.
   */
  private function write(array $semantic, UserInterface $account): Expense {
    $expense = $this->entities->getStorage('agency_expense')->create([
      'amount' => $semantic['amount'],
      'assignment_uuid' => $semantic['assignment_uuid'],
      'category' => isset($semantic['category_uuid'])
        ? $this->categoryId($semantic['category_uuid'])
        : NULL,
      'status' => 'drafted',
      'owner_uid' => $account->id(),
      'revision_created' => $this->time->getCurrentTime(),
    ]);
    $expense->save();
    if (!$expense instanceof Expense) {
      throw new ExpenseRefusal('failed');
    }
    return $expense;
  }

}
