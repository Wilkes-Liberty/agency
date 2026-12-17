<?php

declare(strict_types=1);

namespace Drupal\agency_expense\Authority;

use Drupal\agency\Assignment\AssignmentAuthorityInterface;
use Drupal\agency\Identity\PersonBindingInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Answers expense criteria from engagement assignments.
 *
 * Uses the shared person binding for the acting account and the
 * engagement module's locked assignment reads, so every criterion is
 * checked inside the expense transaction. Without agency_engagement, or
 * without a person binding, every answer is FALSE and the criteria refuse.
 */
final class EngagementAssignmentAuthority implements ExpenseAssignmentAuthorityInterface {

  public function __construct(
    private readonly AccountProxyInterface $currentUser,
    private readonly PersonBindingInterface $people,
    private readonly ?AssignmentAuthorityInterface $assignments = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function holdsActiveAssignment(AccountInterface $account, string $assignment): bool {
    $person = $this->person($account);
    $record = $person === NULL ? NULL : $this->assignments?->assignment($assignment);
    return $record !== NULL && $record['current'] && $record['person'] === $person;
  }

  /**
   * {@inheritdoc}
   */
  public function isAssignedPerson(AccountInterface $account, string $assignment): bool {
    $person = $this->person($account);
    $record = $person === NULL ? NULL : $this->assignments?->assignment($assignment);
    return $record !== NULL && $record['person'] === $person;
  }

  /**
   * {@inheritdoc}
   */
  public function reviewsEngagement(AccountInterface $account, string $assignment): bool {
    $person = $this->person($account);
    return $person !== NULL && $this->assignments !== NULL
      && $this->assignments->reviewsEngagement($person, $assignment);
  }

  /**
   * The bound person of the account, which must be the acting account.
   */
  private function person(AccountInterface $account): ?string {
    if ((int) $account->id() !== (int) $this->currentUser->id()) {
      return NULL;
    }
    return $this->people->currentPerson();
  }

}
