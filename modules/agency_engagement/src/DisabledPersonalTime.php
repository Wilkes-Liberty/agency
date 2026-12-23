<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Core\Session\AccountInterface;

/**
 * Keeps the contributor page closed until the host supplies an access policy.
 */
final class DisabledPersonalTime implements PersonalTimeAccessInterface {

  /**
   * {@inheritdoc}
   */
  public function allows(AccountInterface $account): bool {
    return FALSE;
  }

}
