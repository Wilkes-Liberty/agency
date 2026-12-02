<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Trusted current actor, tenant and transactional evidence boundary.
 *
 * Implementations must check the current Organization and requested history,
 * then independently check stricter private commercial property access. No
 * identity, membership or Discovery grant follows from either check. Callbacks
 * share the caller's SQL connection and must not commit or perform transport.
 */
interface CommerceHistoryGuardInterface {

  /**
   * Throws unless the current actor may read or append this root revision.
   */
  public function assertRoot(string $uuid, int $revisionId, string $operation): void;

  /**
   * Throws unless stricter private commerce property access also permits it.
   */
  public function assertCommerce(string $uuid, int $revisionId, string $operation): void;

  /**
   * Appends required evidence in the same transaction or throws.
   */
  public function recordEvidence(string $uuid, int $revisionId): void;

}
