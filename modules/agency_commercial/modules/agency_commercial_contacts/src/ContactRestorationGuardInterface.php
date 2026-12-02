<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Trusted source authorization for exact native contact history restoration.
 */
interface ContactRestorationGuardInterface {

  /**
   * Verifies source authority, review and exclusion through root commit.
   *
   * The root must equal the current complete preflight projection for this
   * tenant. All source and target writers must be fenced on the same database
   * transaction. A supplied projection or tenant UUID alone grants nothing.
   */
  public function assertRestoring(array $root, string $tenantUuid): void;

  /**
   * Records required transactional evidence without private values.
   */
  public function recordEvidence(array $root, string $tenantUuid): void;

}
