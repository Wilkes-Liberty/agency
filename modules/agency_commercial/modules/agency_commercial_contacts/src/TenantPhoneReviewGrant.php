<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Tenant\TenantContextInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Default phone review grant: the permission, for the installation tenant.
 *
 * Grants review of the tenant that the Agency tenant context resolves, to an
 * authenticated account with `review agency contact phones`. When the tenant
 * is ambiguous or unknown, nothing is granted. A host with finer tenant
 * grants replaces the `agency_commercial_contacts.phone_review_grant`
 * service.
 */
final class TenantPhoneReviewGrant implements PhoneReviewGrantInterface {

  public function __construct(
    private readonly TenantContextInterface $tenants,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function tenant(AccountInterface $account): ?string {
    if (!$account->isAuthenticated() || !$account->hasPermission('review agency contact phones')) {
      return NULL;
    }
    return $this->tenants->tenant();
  }

}
