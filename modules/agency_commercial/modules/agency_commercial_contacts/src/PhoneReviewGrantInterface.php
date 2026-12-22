<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Session\AccountInterface;

/**
 * Resolves the current operator's explicit full-tenant phone review grant.
 *
 * Implementations must check the current tenant and actor independently of
 * Drupal roles, and return NULL for absent, partial or ambiguous grants.
 */
interface PhoneReviewGrantInterface {

  /**
   * Returns the single authorized tenant UUID or NULL to deny review.
   */
  public function tenant(AccountInterface $account): ?string;

}
