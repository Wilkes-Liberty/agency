<?php

declare(strict_types=1);

namespace Drupal\agency_expense\Authority;

use Drupal\Core\Session\AccountInterface;

/**
 * Default authority: no assignment or review answer, so criteria refuse.
 *
 * An installation replaces this service with an adapter that reads its
 * assignment and engagement review records.
 */
final class UnavailableAssignmentAuthority implements ExpenseAssignmentAuthorityInterface {

  /**
   * {@inheritdoc}
   */
  public function holdsActiveAssignment(
    AccountInterface $account,
    string $assignment,
  ): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function isAssignedPerson(
    AccountInterface $account,
    string $assignment,
  ): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function reviewsEngagement(
    AccountInterface $account,
    string $assignment,
  ): bool {
    return FALSE;
  }

}
