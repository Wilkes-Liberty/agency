<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_expense\Kernel;

use Drupal\agency_expense\Entity\Expense;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Shared kernel fixture for expense storage and record.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class ExpenseKernelTestBase extends KernelTestBase {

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
    'agency_expense',
  ];

  /**
   * Synthetic assignment held by the coordinator.
   */
  protected const ASSIGNMENT = '00000000-0000-4000-8000-0000000000ab';

  /**
   * Explicitly authorized principal with a record grant, distinct from uid 1.
   */
  protected User $coordinator;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(
      'agency_expense.assignment_authority',
      SyntheticAssignmentAuthority::class,
    )->addArgument(new Reference('state'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('agency_expense');
    $this->installSchema('agency_expense', [
      'agency_expense_outbox',
      'agency_expense_intent',
      'agency_expense_obligation',
    ]);
    $this->installConfig(['system', 'user', 'audit_chain']);
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'expense_coordinator',
      'label' => 'Expense coordinator',
      'permissions' => ['record agency expenses'],
    ])->save();
    $this->coordinator = User::create([
      'name' => 'example-expense-coordinator',
      'status' => 1,
      'roles' => ['expense_coordinator'],
    ]);
    $this->coordinator->save();
    $this->grantFacts('active', $this->coordinator, self::ASSIGNMENT);
    $this->container->get('current_user')->setAccount($this->coordinator);
  }

  /**
   * Adds one synthetic assignment fact for an account.
   *
   * @param string $fact
   *   One of active, person or reviews.
   * @param \Drupal\user\Entity\User $account
   *   The account.
   * @param string $assignment
   *   Assignment UUID.
   */
  protected function grantFacts(string $fact, User $account, string $assignment): void {
    $state = $this->container->get('state');
    $facts = $state->get(SyntheticAssignmentAuthority::KEY, []);
    $facts[$fact][(int) $account->id()][] = $assignment;
    $state->set(SyntheticAssignmentAuthority::KEY, $facts);
  }

  /**
   * Removes every synthetic fact of one kind for an account.
   */
  protected function revokeFacts(string $fact, User $account): void {
    $state = $this->container->get('state');
    $facts = $state->get(SyntheticAssignmentAuthority::KEY, []);
    unset($facts[$fact][(int) $account->id()]);
    $state->set(SyntheticAssignmentAuthority::KEY, $facts);
  }

  /**
   * Creates an active account holding one grant through its own role.
   */
  protected function grantedUser(string $name, string $permission): User {
    Role::create([
      'id' => $name,
      'label' => $name,
      'permissions' => [$permission],
    ])->save();
    $account = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => [$name],
    ]);
    $account->save();
    return $account;
  }

  /**
   * Creates the category vocabulary and one synthetic term.
   */
  protected function categoryTerm(string $vocabulary = Expense::CATEGORY_VOCABULARY): Term {
    if (!Vocabulary::load($vocabulary)) {
      Vocabulary::create(['vid' => $vocabulary, 'name' => $vocabulary])
        ->save();
    }
    $term = Term::create(['vid' => $vocabulary, 'name' => 'Example category']);
    $term->save();
    return $term;
  }

  /**
   * Builds a synthetic expense that is not yet recorded.
   *
   * @param array<string, mixed> $overrides
   *   Field values.
   *
   * @return array<string, mixed>
   *   Create values.
   */
  protected function expenseValues(array $overrides = []): array {
    return $overrides + [
      'amount' => '12.50',
      'assignment_uuid' => self::ASSIGNMENT,
      'status' => 'drafted',
      'owner_uid' => (int) $this->coordinator->id(),
    ];
  }

  /**
   * Creates a synthetic expense record without saving it.
   *
   * @param array<string, mixed> $overrides
   *   Field values.
   *
   * @return \Drupal\agency_expense\Entity\Expense
   *   Unsaved expense.
   */
  protected function createExpense(array $overrides = []): Expense {
    $expense = $this->container->get('entity_type.manager')
      ->getStorage('agency_expense')
      ->create($this->expenseValues($overrides));
    $this->assertInstanceOf(Expense::class, $expense);
    return $expense;
  }

  /**
   * Whether a service id is registered.
   *
   * PHPStan treats ContainerInterface::has() as false for unknown ids.
   */
  protected function hasService(string $id): bool {
    return in_array($id, $this->container->getServiceIds(), TRUE);
  }

  /**
   * Creates an authenticated account that is not user 1.
   */
  protected function authenticatedUser(): User {
    $account = User::create([
      'name' => 'expense-reader',
      'status' => 1,
    ]);
    $account->save();
    return $account;
  }

}
