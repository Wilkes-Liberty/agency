<?php

declare(strict_types=1);

namespace Drupal\agency\Tenant;

/**
 * Lists tenants named by one kind of stored record.
 *
 * Tag a service `agency.tenant_source` so the default tenant context can find
 * the only tenant of an installation that has not configured one.
 */
interface TenantSourceInterface {

  /**
   * Returns distinct tenant UUIDs, at most $limit of them.
   *
   * @return list<string>
   *   Tenant UUIDs in any order.
   */
  public function tenants(int $limit): array;

}
