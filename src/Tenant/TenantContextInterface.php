<?php

declare(strict_types=1);

namespace Drupal\agency\Tenant;

/**
 * Resolves the tenant this installation serves.
 *
 * Services that act for "the" tenant, such as default review grants, ask this
 * contract. Implementations return NULL when the tenant is unknown or
 * ambiguous, so callers fail closed. A host that serves several tenants
 * replaces the `agency.tenant_context` service with one that knows the
 * current tenant.
 */
interface TenantContextInterface {

  /**
   * The tenant comes from the agency.settings:installation_tenant setting.
   */
  public const CONFIGURED = 'configured';

  /**
   * No tenant is configured and records name exactly one tenant.
   */
  public const ONLY_TENANT = 'only_tenant';

  /**
   * No tenant is configured and no records name a tenant yet.
   */
  public const NO_TENANT = 'no_tenant';

  /**
   * No tenant is configured and records name more than one tenant.
   */
  public const AMBIGUOUS = 'ambiguous';

  /**
   * Returns the tenant UUID, or NULL when it cannot be resolved.
   */
  public function tenant(): ?string;

  /**
   * Returns how the tenant was resolved, as one of the class constants.
   *
   * A replacement service may return its own value; callers treat an unknown
   * value as unresolved unless tenant() returns a UUID.
   */
  public function resolution(): string;

}
