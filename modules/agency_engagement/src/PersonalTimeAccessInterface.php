<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Core\Session\AccountInterface;

/**
 * Host opt-in for the contributor page, separate from locked record access.
 */
interface PersonalTimeAccessInterface {

  /**
   * Checks current native authority and the account's recording permission.
   */
  public function allows(AccountInterface $account): bool;

}
