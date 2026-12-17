<?php

declare(strict_types=1);

namespace Drupal\agency_availability\Exception;

/**
 * Carries an allowlisted public reason without availability payload.
 */
final class AvailabilityRefusal extends \RuntimeException {

  /**
   * Stable refusal reason, without diagnostic payload.
   */
  public readonly string $reason;

  public function __construct(string $reason) {
    $this->reason = in_array($reason, [
      'forbidden',
      'identity_unavailable',
      'invalid',
      'timeout',
      'not_found',
      'offer_not_current',
      'capacity_exceeded',
      'failed',
    ], TRUE) ? $reason : 'failed';
    parent::__construct($this->reason);
  }

}
