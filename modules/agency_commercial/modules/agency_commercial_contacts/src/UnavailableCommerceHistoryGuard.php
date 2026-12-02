<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

/**
 * Leaves private commerce history unavailable until its authority qualifies.
 */
final class UnavailableCommerceHistoryGuard implements CommerceHistoryGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertRoot(string $uuid, int $revisionId, string $operation): void {
    throw new \LogicException('commerce_history_authority_unqualified');
  }

  /**
   * {@inheritdoc}
   */
  public function assertCommerce(string $uuid, int $revisionId, string $operation): void {
    throw new \LogicException('commerce_history_authority_unqualified');
  }

  /**
   * {@inheritdoc}
   */
  public function recordEvidence(string $uuid, int $revisionId): void {
    throw new \LogicException('commerce_history_evidence_unqualified');
  }

}
