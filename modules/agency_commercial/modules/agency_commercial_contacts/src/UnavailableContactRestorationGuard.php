<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * A host must qualify its complete source and writer boundary before copying.
 */
final class UnavailableContactRestorationGuard implements ContactRestorationGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertRestoring(array $root, string $tenantUuid): void {
    throw new \LogicException('contact_restoration_unqualified');
  }

  /**
   * {@inheritdoc}
   */
  public function recordEvidence(array $root, string $tenantUuid): void {
    throw new \LogicException('contact_restoration_unqualified');
  }

}
