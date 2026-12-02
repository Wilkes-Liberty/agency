<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Refuses reconstruction without a qualified private migration reader.
 */
final class UnavailableContactProjectionGuard implements ContactProjectionGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertReading(array $mapping, string $tenantUuid): void {
    throw new \LogicException('contact_projection_unqualified');
  }

}
