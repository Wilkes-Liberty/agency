<?php

declare(strict_types=1);

namespace Drupal\agency\Tenant;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Resolves the installation tenant from configuration or stored records.
 *
 * Order: the configured agency.settings:installation_tenant; otherwise the
 * single distinct tenant named by every tagged tenant source together;
 * otherwise NULL. Several tenants, or none, resolve to NULL, so callers fail
 * closed.
 */
final class InstallationTenantContext implements TenantContextInterface {

  /**
   * Constructs the context.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Reads the configured installation tenant.
   * @param iterable<\Drupal\agency\Tenant\TenantSourceInterface> $sources
   *   Services that list tenants named by stored records.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly iterable $sources,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function tenant(): ?string {
    return $this->resolve()[0];
  }

  /**
   * {@inheritdoc}
   */
  public function resolution(): string {
    return $this->resolve()[1];
  }

  /**
   * Returns the configured tenant, or NULL when none is set.
   */
  public function configured(): ?string {
    $tenant = $this->configFactory->get('agency.settings')->get('installation_tenant');
    // Stored tenant UUIDs are lowercase; PostgreSQL and SQLite compare case.
    return is_string($tenant) && Uuid::isValid($tenant) ? strtolower($tenant) : NULL;
  }

  /**
   * Resolves the tenant and how it was found.
   *
   * @return array{0: string|null, 1: string}
   *   The tenant UUID or NULL, and the resolution constant.
   */
  private function resolve(): array {
    $configured = $this->configured();
    if ($configured !== NULL) {
      return [$configured, self::CONFIGURED];
    }
    $found = [];
    foreach ($this->sources as $source) {
      if (!$source instanceof TenantSourceInterface) {
        continue;
      }
      foreach ($source->tenants(2) as $tenant) {
        if (Uuid::isValid($tenant)) {
          $found[$tenant] = TRUE;
        }
      }
      if (count($found) > 1) {
        return [NULL, self::AMBIGUOUS];
      }
    }
    return $found === [] ? [NULL, self::NO_TENANT] : [(string) array_key_first($found), self::ONLY_TENANT];
  }

}
