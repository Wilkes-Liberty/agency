<?php

declare(strict_types=1);

namespace Drupal\agency_expense\Authority;

use Drupal\Core\Session\AccountInterface;

/**
 * Answers expense criteria over the expense's assignment link.
 *
 * Expense actions call these methods inside their own transaction, on the
 * shared database connection, after the local grant check. An
 * implementation reads current assignment and engagement review authority
 * and returns FALSE when it cannot answer. It must not write, commit,
 * grant a permission or infer authority from an expense record.
 */
interface ExpenseAssignmentAuthorityInterface {

  /**
   * Whether the account's person holds this accepted, current assignment.
   *
   * Backs the active_assignment_exists criterion.
   */
  public function holdsActiveAssignment(
    AccountInterface $account,
    string $assignment,
  ): bool;

  /**
   * Whether the account is the person the assignment belongs to.
   *
   * Backs the approver_is_not_submitter criterion together with the
   * expense owner check.
   */
  public function isAssignedPerson(
    AccountInterface $account,
    string $assignment,
  ): bool;

  /**
   * Whether the account currently reviews the assignment's engagement.
   *
   * Backs the approver_reviews_engagement criterion. A review grant on
   * expenses alone never satisfies it.
   */
  public function reviewsEngagement(
    AccountInterface $account,
    string $assignment,
  ): bool;

}
