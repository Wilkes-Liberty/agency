<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Refuses claim access until a qualified migration adapter is supplied.
 */
final class UnavailableSourceClaimGuard implements SourceClaimGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertAccess(array $scope, string $operation, ?array $claims): void {
    throw new \LogicException('contact_claims_unqualified');
  }

  /**
   * {@inheritdoc}
   */
  public function recordEvidence(array $scope, int $inserted): void {
    throw new \LogicException('contact_claims_unqualified');
  }

}
