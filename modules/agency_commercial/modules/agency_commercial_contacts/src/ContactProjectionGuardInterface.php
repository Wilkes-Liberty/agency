<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Current private authority for structural contact-history reconstruction.
 */
interface ContactProjectionGuardInterface {

  /**
   * Qualifies a retained map against its trusted source review and tenant.
   *
   * The map contains structure and identity bindings, not source field values.
   * It grants no authority. Verify its exact reviewed provenance and current
   * actor, and exclude all source/target writers through the caller's commit.
   * Use the same connection; do not commit or perform external transport.
   */
  public function assertReading(array $mapping, string $tenantUuid): void;

}
