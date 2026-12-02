<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Trusted source review, private access and writer exclusion for claim copy.
 *
 * Scope and supplied claims never establish authority. Implementations verify
 * the current source review and actor, the source-to-native tenant binding and
 * all source/target writers' exclusion through the caller's transaction commit.
 * Callbacks use that same connection and do not commit or perform transport.
 */
interface SourceClaimGuardInterface {

  /**
   * Verifies current private access and, for restore, the complete source set.
   *
   * Scope has source host/tenant identifiers and the native tenant_uuid.
   * Read passes NULL claims; restore passes the exact reviewed source rows.
   */
  public function assertAccess(
    array $scope,
    string $operation,
    ?array $claims,
  ): void;

  /**
   * Persists required minimized evidence in the same transaction.
   */
  public function recordEvidence(array $scope, int $inserted): void;

}
