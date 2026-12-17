<?php

declare(strict_types=1);

namespace Drupal\agency_personnel\Exception;

use Drupal\agency\Correction\CorrectionRefusal;

/**
 * Carries an allowlisted public reason without arrangement payload.
 */
final class ArrangementRefusal extends \RuntimeException {

  /**
   * Arrangement reasons; correction reasons pass through unchanged.
   */
  private const REASONS = [
    'stale',
    'invalid_state',
    'self_review_denied',
  ];

  /**
   * Stable refusal reason, without diagnostic payload.
   */
  public readonly string $reason;

  public function __construct(string $reason) {
    $this->reason = in_array($reason, self::REASONS, TRUE)
      || in_array($reason, CorrectionRefusal::REASONS, TRUE) ? $reason : 'failed';
    parent::__construct($this->reason);
  }

}
