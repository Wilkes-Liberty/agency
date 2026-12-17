<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_expense\Kernel;

use Drupal\agency_expense\Authority\ExpenseAssignmentAuthorityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Test authority reading synthetic assignment facts from state.
 *
 * Facts are keyed by account id: 'active' and 'person' list assignment
 * UUIDs the account holds; 'reviews' lists assignments whose engagement
 * the account reviews.
 */
final class SyntheticAssignmentAuthority implements ExpenseAssignmentAuthorityInterface {

  /**
   * State key holding the facts.
   */
  public const KEY = 'agency_expense_test.authority';

  public function __construct(private readonly StateInterface $state) {}

  /**
   * {@inheritdoc}
   */
  public function holdsActiveAssignment(
    AccountInterface $account,
    string $assignment,
  ): bool {
    return $this->holds('active', $account, $assignment);
  }

  /**
   * {@inheritdoc}
   */
  public function isAssignedPerson(
    AccountInterface $account,
    string $assignment,
  ): bool {
    return $this->holds('active', $account, $assignment)
      || $this->holds('person', $account, $assignment);
  }

  /**
   * {@inheritdoc}
   */
  public function reviewsEngagement(
    AccountInterface $account,
    string $assignment,
  ): bool {
    return $this->holds('reviews', $account, $assignment);
  }

  /**
   * Whether the fact list for the account names the assignment.
   */
  private function holds(
    string $fact,
    AccountInterface $account,
    string $assignment,
  ): bool {
    $facts = $this->state->get(self::KEY, []);
    return in_array(
      $assignment,
      $facts[$fact][(int) $account->id()] ?? [],
      TRUE,
    );
  }

}
