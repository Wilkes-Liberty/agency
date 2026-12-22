<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Session\AccountInterface;

/**
 * Resolves the current operator's full-tenant phone review grant.
 *
 * The default, TenantPhoneReviewGrant, grants the installation tenant to an
 * account with the review permission. A host with its own tenant grants
 * replaces the `agency_commercial_contacts.phone_review_grant` service.
 * Implementations return NULL for absent, partial or ambiguous grants.
 */
interface PhoneReviewGrantInterface {

  /**
   * Returns the single authorized tenant UUID or NULL to deny review.
   */
  public function tenant(AccountInterface $account): ?string;

}
