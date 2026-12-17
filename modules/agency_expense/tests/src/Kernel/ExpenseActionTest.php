<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_expense\Kernel;

use Drupal\agency_expense\Entity\Expense;
use Drupal\agency_expense\Exception\ExpenseRefusal;
use Drupal\agency_expense\ExpenseLifecycle;
use Drupal\agency_expense\ReimbursementObligations;
use Drupal\agency_staff\Storage\DomainStore;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Deny paths, criteria, replay, rollback and evidence for expense actions.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ExpenseActionTest extends ExpenseKernelTestBase {

  /**
   * Synthetic assignment the coordinator does not hold.
   */
  private const OTHER_ASSIGNMENT = '00000000-0000-4000-8000-0000000000ac';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'options',
    'taxonomy',
    'key',
    'encrypt',
    'audit_chain',
    'field_guard',
    'agency',
    'agency_staff',
    'agency_expense',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (DomainStore::TYPES as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * Anonymous callers cannot record an expense.
   */
  public function testAnonymousIsForbidden(): void {
    $this->container->get('current_user')
      ->setAccount(new AnonymousUserSession());
    $this->assertRefusal('forbidden', [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
    ], 'record-anon-key');
  }

  /**
   * An authenticated account without the explicit grant is refused.
   */
  public function testAuthenticatedWithoutPermissionIsForbidden(): void {
    $this->container->get('current_user')
      ->setAccount($this->authenticatedUser());
    $this->assertRefusal('forbidden', [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
    ], 'record-auth-key');
  }

  /**
   * User 1 is refused without an explicit expense grant.
   */
  public function testUserOneWithoutExplicitGrantIsForbidden(): void {
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $this->container->get('current_user')->setAccount($admin);
    $this->assertRefusal('forbidden', [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
    ], 'record-admin-key');
  }

  /**
   * A caller-supplied tenant argument is never accepted.
   */
  public function testTenantArgumentIsForbidden(): void {
    $this->assertRefusal('forbidden', [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
      'tenant' => 'other',
    ], 'record-tenant-key');
  }

  /**
   * A request deadline that has already passed is a timeout.
   */
  public function testExpiredNotAfterIsTimeout(): void {
    $this->assertRefusal('timeout', [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
      'not_after' => $this->container->get('datetime.time')
        ->getCurrentTime() - 1,
    ], 'record-timeout-key');
    $this->assertSame(0, $this->expenseCount());
  }

  /**
   * An undersized idempotency key is refused.
   */
  public function testInvalidIdempotencyKeyIsRefused(): void {
    $this->assertRefusal('invalid', [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
    ], 'short');
  }

  /**
   * A missing or non-positive amount is refused.
   */
  public function testInvalidAmountIsRefused(): void {
    $this->assertRefusal('invalid', [], 'record-missing-amount');
    $this->assertRefusal('invalid', [
      'amount' => '0',
      'assignment_uuid' => self::ASSIGNMENT,
    ], 'record-zero-amount');
    $this->assertRefusal('invalid', [
      'amount' => '-1.00',
      'assignment_uuid' => self::ASSIGNMENT,
    ], 'record-negative-amount');
    $this->assertSame(0, $this->expenseCount());
  }

  /**
   * The same key with a different payload is refused.
   */
  public function testReplayWithDifferentPayloadIsRefused(): void {
    $record = $this->container->get('agency_expense.record');
    $first = $record->record($this->input('12.50'), 'record-replay-key');
    $this->assertSame('committed', $first['outcome']);
    try {
      $record->record($this->input('20.00'), 'record-replay-key');
      $this->fail('A drifted payload must be refused.');
    }
    catch (ExpenseRefusal $exception) {
      $this->assertSame('invalid', $exception->reason);
    }
    $this->assertSame(1, $this->expenseCount());
  }

  /**
   * The same key and payload returns the original receipt.
   */
  public function testReplayReturnsOriginalReceipt(): void {
    $record = $this->container->get('agency_expense.record');
    $first = $record->record($this->input('12.50'), 'record-same-key');
    $second = $record->record($this->input('12.50'), 'record-same-key');
    $this->assertSame($first, $second);
    $this->assertSame(1, $this->expenseCount());
  }

  /**
   * A first record stores a drafted row and required minimized evidence.
   */
  public function testRecordCreatesDraftedWithRequiredEvidence(): void {
    $assignment = '00000000-0000-4000-8000-0000000000ab';
    $result = $this->container->get('agency_expense.record')
      ->record([
        'amount' => '12.50',
        'assignment_uuid' => $assignment,
      ], 'record-create-key');
    $this->assertSame('committed', $result['outcome']);
    $this->assertSame('drafted', $result['receipt']['state']);
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_expense');
    $loaded = $storage->loadByProperties([
      'uuid' => $result['receipt']['expense_id'],
    ]);
    $expense = reset($loaded);
    $this->assertInstanceOf(Expense::class, $expense);
    $this->assertSame(12.5, (float) $expense->get('amount')->value);
    $this->assertSame($assignment, $expense->get('assignment_uuid')->value);
    $this->assertSame('drafted', $expense->get('status')->value);
    $row = $this->container->get('database')
      ->select('agency_expense_outbox', 'o')
      ->fields('o')
      ->execute()
      ->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame('recordExpense', $row['operation']);
    $metadata = json_decode($row['metadata'], TRUE, 16, JSON_THROW_ON_ERROR);
    $this->assertSame($expense->uuid(), $metadata['expense_id']);
    $this->assertArrayNotHasKey('amount', $metadata);
    $this->assertArrayNotHasKey('assignment_uuid', $metadata);
    $this->assertArrayNotHasKey('contact', $metadata);
    $this->assertArrayNotHasKey('token', $metadata);
  }

  /**
   * Recording does not create Discovery records when that module is present.
   */
  public function testRecordDoesNotCreateDiscoveryRecords(): void {
    $before = [];
    foreach (DomainStore::TYPES as $type) {
      $before[$type] = (int) $this->container->get('entity_type.manager')
        ->getStorage($type)
        ->getQuery()
        ->accessCheck(FALSE)
        ->count()
        ->execute();
    }
    $this->container->get('agency_expense.record')
      ->record($this->input('12.50'), 'record-isolated-key');
    foreach (DomainStore::TYPES as $type) {
      $after = (int) $this->container->get('entity_type.manager')
        ->getStorage($type)
        ->getQuery()
        ->accessCheck(FALSE)
        ->count()
        ->execute();
      $this->assertSame($before[$type], $after, $type);
    }
  }

  /**
   * No action service or public method marks an expense reimbursed.
   */
  public function testNoActionMarksAnExpenseReimbursed(): void {
    $this->assertFalse($this->hasService('agency_expense.reimburse'));
    $this->assertTrue($this->hasService('agency_expense.record'));
    $this->assertTrue($this->hasService('agency_expense.lifecycle'));
    $methods = array_map(
      static fn(\ReflectionMethod $method): string => $method->getName(),
      (new \ReflectionClass(ExpenseLifecycle::class))
        ->getMethods(\ReflectionMethod::IS_PUBLIC),
    );
    sort($methods);
    $this->assertSame([
      '__construct',
      'approve',
      'attachAssignment',
      'reject',
      'requestReimbursement',
      'submit',
    ], $methods);
  }

  /**
   * A record without an assignment link is invalid.
   */
  public function testRecordWithoutAssignmentIsInvalid(): void {
    $this->assertRefusal('invalid', [
      'amount' => '12.50',
    ], 'record-no-assignment');
    $this->assertSame(0, $this->expenseCount());
  }

  /**
   * Criterion active_assignment_exists refuses another person's assignment.
   */
  public function testRecordOnAssignmentNotHeldIsRefused(): void {
    $this->assertRefusal('no_active_assignment', [
      'amount' => '12.50',
      'assignment_uuid' => self::OTHER_ASSIGNMENT,
    ], 'record-foreign-assignment');
    $this->assertSame(0, $this->expenseCount());
    $this->assertSame(0, $this->outboxCount());
  }

  /**
   * A category must be a published term of the category vocabulary.
   */
  public function testCategoryMustBeCategoryVocabularyTerm(): void {
    $category = $this->categoryTerm();
    $result = $this->container->get('agency_expense.record')->record(
      $this->input() + ['category_uuid' => $category->uuid()],
      'record-category-key',
    );
    $expense = $this->expense($result['receipt']['expense_id']);
    $this->assertSame(
      (int) $category->id(),
      (int) $expense->get('category')->target_id,
    );
    $foreign = $this->categoryTerm('example_other_vocabulary');
    $this->assertRefusal(
      'invalid',
      $this->input() + ['category_uuid' => $foreign->uuid()],
      'record-foreign-category',
    );
    $unpublished = $this->categoryTerm();
    $unpublished->setUnpublished()->save();
    $this->assertRefusal(
      'invalid',
      $this->input() + ['category_uuid' => $unpublished->uuid()],
      'record-unpublished-category',
    );
    $this->assertSame(1, $this->expenseCount());
  }

  /**
   * Record, submit, approve, request and settle; each step is a revision.
   */
  public function testFullLifecycleEndsReimbursedOnlyByOutcome(): void {
    $receipt_file = '00000000-0000-4000-8000-0000000000fe';
    $expense = $this->submitted($receipt_file);
    $this->assertSame($receipt_file, $expense->get('receipt_reference')->value);
    $reviewer = $this->reviewer();
    $approved = $this->lifecycle()->approve(
      $this->target($expense),
      'approve-flow-key',
    );
    $this->assertSame('approved', $approved['receipt']['state']);
    $expense = $this->expense($expense->uuid());
    $this->assertSame((int) $reviewer->id(), (int) $expense->get('reviewer_uid')->value);
    $this->assertSame([], $this->obligations()->pending());
    $requested = $this->lifecycle()->requestReimbursement(
      $this->target($expense),
      'request-flow-key',
    );
    $this->assertSame(
      'reimbursement_requested',
      $requested['receipt']['state'],
    );
    $pending = $this->obligations()->pending();
    $this->assertCount(1, $pending);
    $this->assertSame($requested['receipt']['obligation_id'], $pending[0]['obligation_id']);
    $this->assertSame($expense->uuid(), $pending[0]['expense_id']);
    $this->assertSame(12.5, (float) $pending[0]['amount']);
    $settled = $this->obligations()->recordOutcome([
      'obligation_id' => $pending[0]['obligation_id'],
      'outcome_id' => 'example-outcome-0001',
      'state' => 'settled',
    ]);
    $this->assertSame('reimbursed', $settled['receipt']['state']);
    $this->assertSame([], $this->obligations()->pending());
    $expense = $this->expense($expense->uuid());
    $this->assertSame('reimbursed', $expense->get('status')->value);
    $this->assertSame([
      'drafted',
      'submitted',
      'approved',
      'reimbursement_requested',
      'reimbursed',
    ], $this->stateHistory($expense));
    $operations = [];
    $rows = $this->container->get('database')
      ->select('agency_expense_outbox', 'o')
      ->fields('o', ['operation', 'metadata'])
      ->execute();
    foreach ($rows as $row) {
      $metadata = json_decode($row->metadata, TRUE, 16, JSON_THROW_ON_ERROR);
      $operations[$metadata['revision_id']] = $row->operation;
    }
    ksort($operations);
    $operations = array_values($operations);
    $this->assertSame([
      'recordExpense',
      'submitExpense',
      'approveExpense',
      'requestReimbursement',
      'recordPaymentOutcome',
    ], $operations);
    foreach ($this->outboxMetadata() as $metadata) {
      foreach (['amount', 'receipt_reference', 'reason', 'category'] as $field) {
        $this->assertArrayNotHasKey($field, $metadata);
      }
    }
  }

  /**
   * Submitting needs the record grant, own record and an active assignment.
   */
  public function testSubmitDenials(): void {
    $result = $this->container->get('agency_expense.record')
      ->record($this->input(), 'record-submit-deny');
    $expense = $this->expense($result['receipt']['expense_id']);
    $other = $this->grantedUser('example-other-recorder', 'record agency expenses');
    $this->grantFacts('active', $other, self::ASSIGNMENT);
    $this->container->get('current_user')->setAccount($other);
    $this->assertLifecycleRefusal('not_found', 'submit', $this->target($expense), 'submit-not-owner');
    $this->container->get('current_user')->setAccount($this->coordinator);
    $this->revokeFacts('active', $this->coordinator);
    $this->assertLifecycleRefusal('no_active_assignment', 'submit', $this->target($expense), 'submit-no-assignment');
    $this->assertSame('drafted', $this->expense($expense->uuid())->get('status')->value);
    $this->assertSame(1, $this->outboxCount());
  }

  /**
   * A reviewer cannot approve an expense they submitted.
   */
  public function testSelfApprovalIsRefused(): void {
    $expense = $this->submitted();
    Role::load('expense_coordinator')
      ->grantPermission('review agency expenses')
      ->save();
    $this->grantFacts('reviews', $this->coordinator, self::ASSIGNMENT);
    $this->assertLifecycleRefusal('self_review_denied', 'approve', $this->target($expense), 'approve-self');
    $this->assertSame('submitted', $this->expense($expense->uuid())->get('status')->value);
  }

  /**
   * A reviewer who is the assignment's person is refused as the submitter.
   */
  public function testAssignedPersonCannotReview(): void {
    $expense = $this->submitted();
    $reviewer = $this->reviewer();
    $this->grantFacts('person', $reviewer, self::ASSIGNMENT);
    $this->assertLifecycleRefusal('self_review_denied', 'approve', $this->target($expense), 'approve-person');
  }

  /**
   * The review grant alone does not confer engagement review authority.
   */
  public function testReviewerWithoutEngagementAuthorityIsRefused(): void {
    $expense = $this->submitted();
    $reviewer = $this->reviewer();
    $this->revokeFacts('reviews', $reviewer);
    foreach (['approve', 'reject', 'requestReimbursement'] as $method) {
      $input = $this->target($expense);
      if ($method === 'reject') {
        $input['reason'] = 'Example reason';
      }
      $this->assertLifecycleRefusal('not_engagement_reviewer', $method, $input, 'deny-' . $method);
    }
    $no_grant = $this->authenticatedUser();
    $this->grantFacts('reviews', $no_grant, self::ASSIGNMENT);
    $this->container->get('current_user')->setAccount($no_grant);
    $this->assertLifecycleRefusal('forbidden', 'approve', $this->target($expense), 'approve-no-grant');
    $this->assertSame('submitted', $this->expense($expense->uuid())->get('status')->value);
  }

  /**
   * Reimbursement is requested only for an approved expense.
   */
  public function testReimbursementBeforeApprovalIsRefused(): void {
    $expense = $this->submitted();
    $this->reviewer();
    $this->assertLifecycleRefusal('conflict', 'requestReimbursement', $this->target($expense), 'request-early');
    $this->assertSame([], $this->obligations()->pending());
    $this->assertSame('submitted', $this->expense($expense->uuid())->get('status')->value);
  }

  /**
   * Rejection is terminal and keeps its reason on the revision.
   */
  public function testRejectRequiresReasonAndIsTerminal(): void {
    $expense = $this->submitted();
    $this->reviewer();
    $this->assertLifecycleRefusal('invalid', 'reject', $this->target($expense), 'reject-no-reason');
    $rejected = $this->lifecycle()->reject(
      $this->target($expense) + ['reason' => 'Example reason'],
      'reject-key-0001',
    );
    $this->assertSame('rejected', $rejected['receipt']['state']);
    $expense = $this->expense($expense->uuid());
    $this->assertSame('Example reason', $expense->get('rejection_reason')->value);
    $this->assertLifecycleRefusal('conflict', 'approve', $this->target($expense), 'approve-after-reject');
  }

  /**
   * A second reviewer acting on a stale revision is refused.
   */
  public function testConcurrentReviewerOnStaleRevisionIsRefused(): void {
    $expense = $this->submitted();
    $this->reviewer();
    $seen = $this->target($expense);
    $this->lifecycle()->approve($seen, 'approve-first-key');
    $second = $this->reviewer('example-second-reviewer');
    $this->container->get('current_user')->setAccount($second);
    $this->assertLifecycleRefusal('conflict', 'reject', $seen + ['reason' => 'Example reason'], 'reject-stale-key');
    $this->assertSame('approved', $this->expense($expense->uuid())->get('status')->value);
    $this->assertSame(3, $this->outboxCount());
  }

  /**
   * The same key and payload replays; a drifted payload is refused.
   */
  public function testLifecycleReplayIsIdempotent(): void {
    $expense = $this->submitted();
    $this->reviewer();
    $input = $this->target($expense);
    $first = $this->lifecycle()->approve($input, 'approve-replay-key');
    $second = $this->lifecycle()->approve($input, 'approve-replay-key');
    $this->assertSame($first, $second);
    $this->assertSame(3, $this->outboxCount());
    $this->assertLifecycleRefusal('invalid', 'approve', ['revision_id' => $input['revision_id'] + 1] + $input, 'approve-replay-key');
    $request = $this->lifecycle()->requestReimbursement(
      $this->target($this->expense($expense->uuid())),
      'request-replay-key',
    );
    $again = $this->lifecycle()->requestReimbursement(
      ['revision_id' => $request['receipt']['revision_id'] - 1]
      + $this->target($expense),
      'request-replay-key',
    );
    $this->assertSame($request, $again);
    $this->assertCount(1, $this->obligations()->pending());
  }

  /**
   * An outcome replays without a second revision; another outcome collides.
   */
  public function testPaymentOutcomeReplayAndCollision(): void {
    $obligation = $this->requested();
    $outcome = [
      'obligation_id' => $obligation,
      'outcome_id' => 'example-outcome-0002',
      'state' => 'settled',
    ];
    $first = $this->obligations()->recordOutcome($outcome);
    $replay = $this->obligations()->recordOutcome($outcome);
    $this->assertSame($first, $replay);
    $expense = $this->expense($first['receipt']['expense_id']);
    $this->assertCount(5, $this->stateHistory($expense));
    try {
      $this->obligations()->recordOutcome(
        ['outcome_id' => 'example-outcome-0003'] + $outcome,
      );
      $this->fail('A second outcome must be refused.');
    }
    catch (ExpenseRefusal $exception) {
      $this->assertSame('collision', $exception->reason);
    }
    foreach ([
      ['state' => 'reversed'] + $outcome,
      ['obligation_id' => '00000000-0000-4000-8000-0000000000cd'] + $outcome,
      $outcome + ['amount' => '12.50'],
    ] as $index => $invalid) {
      try {
        $this->obligations()->recordOutcome($invalid);
        $this->fail('Outcome ' . $index . ' must be refused.');
      }
      catch (ExpenseRefusal $exception) {
        $this->assertContains($exception->reason, ['invalid', 'not_found']);
      }
    }
    $this->assertCount(5, $this->stateHistory($expense));
  }

  /**
   * Refused and failed outcomes are kept on the obligation; nothing pays.
   *
   * Failure modes: a refused or failed payment marks the expense
   * reimbursed, is lost, records twice on replay, or is overwritten by a
   * later outcome for the same obligation.
   *
   * @dataProvider unpaidOutcomes
   */
  #[DataProvider('unpaidOutcomes')]
  public function testRefusedOrFailedOutcomeIsRecordedOnTheObligation(string $state): void {
    $obligation = $this->requested();
    $outcome = [
      'obligation_id' => $obligation,
      'outcome_id' => 'example-outcome-' . $state,
      'state' => $state,
    ];
    $events = $this->outboxCount();
    $first = $this->obligations()->recordOutcome($outcome);
    $this->assertSame('reimbursement_requested', $first['receipt']['state']);
    $this->assertSame($state, $first['receipt']['outcome_state']);
    $expense = $this->expense($first['receipt']['expense_id']);
    $this->assertSame('reimbursement_requested', $expense->get('status')->value);
    $this->assertCount(4, $this->stateHistory($expense));
    $this->assertSame($events + 1, $this->outboxCount());
    $row = $this->obligationRow($obligation);
    $this->assertSame($state, $row['outcome_state']);
    $this->assertSame('example-outcome-' . $state, $row['outcome_id']);
    $this->assertSame([], $this->obligations()->pending());

    $this->assertSame($first, $this->obligations()->recordOutcome($outcome));
    $this->assertSame($events + 1, $this->outboxCount());
    foreach ([
      ['state' => 'settled'] + $outcome,
      ['outcome_id' => 'example-outcome-later', 'state' => 'settled'] + $outcome,
    ] as $later) {
      try {
        $this->obligations()->recordOutcome($later);
        $this->fail('A different outcome for a closed obligation must collide.');
      }
      catch (ExpenseRefusal $exception) {
        $this->assertSame('collision', $exception->reason);
      }
    }
    $this->assertSame('reimbursement_requested', $this->expense($expense->uuid())->get('status')->value);
    $this->assertSame($state, $this->obligationRow($obligation)['outcome_state']);
    $this->assertSame($events + 1, $this->outboxCount());
  }

  /**
   * Normalized outcomes that do not pay.
   *
   * @return array<string, array{string}>
   *   Outcome states.
   */
  public static function unpaidOutcomes(): array {
    return ['refused' => ['refused'], 'failed' => ['failed']];
  }

  /**
   * A lifecycle or outcome evidence failure rolls back the write.
   */
  public function testLifecycleEvidenceFailureRollsBack(): void {
    $expense = $this->submitted();
    $this->reviewer();
    $this->lifecycle()->approve($this->target($expense), 'approve-before-fail');
    $expense = $this->expense($expense->uuid());
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_expense_outbox', 'agency_expense_outbox_hidden');
    try {
      $this->assertLifecycleRefusal('failed', 'requestReimbursement', $this->target($expense), 'request-fail-key');
    }
    finally {
      $schema->renameTable('agency_expense_outbox_hidden', 'agency_expense_outbox');
    }
    $this->assertSame('approved', $this->expense($expense->uuid())->get('status')->value);
    $this->assertSame([], $this->obligations()->pending());
    $obligation = $this->lifecycle()->requestReimbursement(
      $this->target($expense),
      'request-fail-key',
    )['receipt']['obligation_id'];
    $schema->renameTable('agency_expense_outbox', 'agency_expense_outbox_hidden');
    try {
      $this->obligations()->recordOutcome([
        'obligation_id' => $obligation,
        'outcome_id' => 'example-outcome-0004',
        'state' => 'settled',
      ]);
      $this->fail('Outcome evidence failure must refuse.');
    }
    catch (ExpenseRefusal $exception) {
      $this->assertSame('failed', $exception->reason);
    }
    finally {
      $schema->renameTable('agency_expense_outbox_hidden', 'agency_expense_outbox');
    }
    $this->assertSame(
      'reimbursement_requested',
      $this->expense($expense->uuid())->get('status')->value,
    );
    $this->assertCount(1, $this->obligations()->pending());
  }

  /**
   * An expense recorded before assignments were required can gain one.
   *
   * Failure modes: someone attaches another person's expense, attaches an
   * assignment the owner does not hold, replaces an existing assignment,
   * or attaches after the expense left drafted.
   */
  public function testAttachAssignmentToEarlierExpense(): void {
    $legacy = $this->createExpense(['assignment_uuid' => NULL]);
    $legacy->save();
    $input = $this->target($legacy) + ['assignment_uuid' => self::ASSIGNMENT];

    $other = $this->grantedUser('example-other-recorder', 'record agency expenses');
    $this->grantFacts('active', $other, self::ASSIGNMENT);
    $this->container->get('current_user')->setAccount($other);
    $this->assertLifecycleRefusal('not_found', 'attachAssignment', $input, 'attach-other-key');
    $this->container->get('current_user')->setAccount($this->reviewer());
    $this->assertLifecycleRefusal('forbidden', 'attachAssignment', $input, 'attach-reviewer-key');

    $this->container->get('current_user')->setAccount($this->coordinator);
    $this->assertLifecycleRefusal('no_active_assignment', 'attachAssignment',
      ['assignment_uuid' => self::OTHER_ASSIGNMENT] + $input, 'attach-unheld-key');
    $this->assertLifecycleRefusal('conflict', 'attachAssignment',
      ['revision_id' => (int) $legacy->getRevisionId() + 1] + $input, 'attach-stale-key');
    $events = $this->outboxCount();
    $this->assertSame([], array_filter([$this->expense($legacy->uuid())->get('assignment_uuid')->value]));

    $attached = $this->lifecycle()->attachAssignment($input, 'attach-own-key');
    $this->assertSame('drafted', $attached['receipt']['state']);
    $this->assertSame($attached, $this->lifecycle()->attachAssignment($input, 'attach-own-key'));
    $this->assertSame($events + 1, $this->outboxCount());
    $expense = $this->expense($legacy->uuid());
    $this->assertSame(self::ASSIGNMENT, $expense->get('assignment_uuid')->value);
    $this->assertSame(['drafted', 'drafted'], $this->stateHistory($expense));

    $this->assertLifecycleRefusal('conflict', 'attachAssignment',
      ['revision_id' => (int) $expense->getRevisionId()] + $input, 'attach-again-key');
    $submitted = $this->lifecycle()->submit($this->target($expense), 'submit-attached-key');
    $this->assertSame('submitted', $submitted['receipt']['state']);
    $after = $this->target($this->expense($legacy->uuid())) + ['assignment_uuid' => self::ASSIGNMENT];
    $this->assertLifecycleRefusal('conflict', 'attachAssignment', $after, 'attach-submitted-key');
  }

  /**
   * Disabling expense storage leaves Discovery installed.
   */
  public function testDisableLeavesStaffIntact(): void {
    $this->assertTrue(
      $this->container->get('module_installer')->uninstall(['agency_expense']),
    );
    $this->assertTrue(
      $this->container->get('module_handler')->moduleExists('agency_staff'),
    );
    $this->assertTrue(
      $this->container->get('database')->schema()
        ->tableExists('agency_discovery'),
    );
  }

  /**
   * An outbox failure rolls back the expense write.
   */
  public function testEvidenceFailureRollsBackTheExpense(): void {
    $schema = $this->container->get('database')->schema();
    $schema->renameTable(
      'agency_expense_outbox',
      'agency_expense_outbox_hidden',
    );
    try {
      $this->assertRefusal('failed', [
        'amount' => '12.50',
        'assignment_uuid' => self::ASSIGNMENT,
      ], 'record-outbox-key');
    }
    finally {
      $schema->renameTable(
        'agency_expense_outbox_hidden',
        'agency_expense_outbox',
      );
    }
    $this->assertSame(0, $this->expenseCount());
  }

  /**
   * Records and submits one expense as the coordinator.
   */
  private function submitted(?string $receipt = NULL): Expense {
    $this->container->get('current_user')->setAccount($this->coordinator);
    $result = $this->container->get('agency_expense.record')
      ->record($this->input(), 'record-' . bin2hex(random_bytes(6)));
    $expense = $this->expense($result['receipt']['expense_id']);
    $input = $this->target($expense);
    if ($receipt !== NULL) {
      $input['receipt_reference'] = $receipt;
    }
    $submitted = $this->lifecycle()->submit($input, 'submit-' . bin2hex(random_bytes(6)));
    $this->assertSame('submitted', $submitted['receipt']['state']);
    return $this->expense($expense->uuid());
  }

  /**
   * Submits, approves and requests reimbursement; returns the obligation.
   */
  private function requested(): string {
    $expense = $this->submitted();
    $this->reviewer();
    $this->lifecycle()->approve($this->target($expense), 'approve-requested');
    return $this->lifecycle()->requestReimbursement(
      $this->target($this->expense($expense->uuid())),
      'request-requested',
    )['receipt']['obligation_id'];
  }

  /**
   * Creates a current reviewer of the synthetic engagement and acts as it.
   */
  private function reviewer(string $name = 'example-expense-reviewer'): User {
    $reviewer = $this->grantedUser($name, 'review agency expenses');
    $this->grantFacts('reviews', $reviewer, self::ASSIGNMENT);
    $this->container->get('current_user')->setAccount($reviewer);
    return $reviewer;
  }

  /**
   * Target input naming the expense's current revision.
   *
   * @return array{expense_uuid: string, revision_id: int}
   *   Command input.
   */
  private function target(Expense $expense): array {
    return [
      'expense_uuid' => (string) $expense->uuid(),
      'revision_id' => (int) $expense->getRevisionId(),
    ];
  }

  /**
   * Loads an expense freshly by UUID.
   */
  private function expense(string $uuid): Expense {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_expense');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $expense = reset($loaded);
    $this->assertInstanceOf(Expense::class, $expense);
    return $expense;
  }

  /**
   * Status of every stored revision, oldest first.
   *
   * @return list<string>
   *   States.
   */
  private function stateHistory(Expense $expense): array {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_expense');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('uuid', $expense->uuid())
      ->sort('revision_id')
      ->execute();
    $states = [];
    foreach (array_keys($ids) as $revision) {
      $states[] = (string) $storage->loadRevision($revision)
        ->get('status')->value;
    }
    return $states;
  }

  /**
   * Reads one obligation row.
   *
   * @return array<string, mixed>
   *   The stored row.
   */
  private function obligationRow(string $id): array {
    $row = $this->container->get('database')
      ->select('agency_expense_obligation', 'o')
      ->fields('o')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    $this->assertIsArray($row);
    return $row;
  }

  /**
   * The lifecycle service.
   */
  private function lifecycle(): ExpenseLifecycle {
    return $this->container->get('agency_expense.lifecycle');
  }

  /**
   * The obligation service.
   */
  private function obligations(): ReimbursementObligations {
    return $this->container->get('agency_expense.obligations');
  }

  /**
   * Asserts a lifecycle action refuses with an allowlisted reason.
   *
   * @param string $reason
   *   Expected refusal.
   * @param string $method
   *   Lifecycle method.
   * @param array<string, mixed> $input
   *   Command input.
   * @param string $key
   *   Idempotency key.
   */
  private function assertLifecycleRefusal(
    string $reason,
    string $method,
    array $input,
    string $key,
  ): void {
    try {
      $this->lifecycle()->{$method}($input, $key);
      $this->fail($method . ' must refuse.');
    }
    catch (ExpenseRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Counts outbox rows.
   */
  private function outboxCount(): int {
    return (int) $this->container->get('database')
      ->select('agency_expense_outbox', 'o')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Decoded metadata of every outbox row.
   *
   * @return list<array<string, mixed>>
   *   Metadata.
   */
  private function outboxMetadata(): array {
    $rows = $this->container->get('database')
      ->select('agency_expense_outbox', 'o')
      ->fields('o', ['metadata'])
      ->execute()
      ->fetchCol();
    return array_map(
      static fn(string $row): array => json_decode($row, TRUE, 16, JSON_THROW_ON_ERROR),
      $rows,
    );
  }

  /**
   * Builds a valid record payload on the principal's own assignment.
   *
   * @return array<string, string>
   *   Command input.
   */
  private function input(string $amount = '12.50'): array {
    return ['amount' => $amount, 'assignment_uuid' => self::ASSIGNMENT];
  }

  /**
   * Asserts recordExpense refuses with an allowlisted reason.
   *
   * @param string $reason
   *   Expected refusal.
   * @param array<string, mixed> $input
   *   Command input.
   * @param string $key
   *   Idempotency key.
   */
  private function assertRefusal(
    string $reason,
    array $input,
    string $key,
  ): void {
    try {
      $this->container->get('agency_expense.record')->record($input, $key);
      $this->fail('recordExpense must refuse.');
    }
    catch (ExpenseRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Counts stored expenses without using entity access.
   */
  private function expenseCount(): int {
    return (int) $this->container->get('entity_type.manager')
      ->getStorage('agency_expense')
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

}
