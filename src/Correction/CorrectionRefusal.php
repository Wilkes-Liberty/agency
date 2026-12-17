<?php

declare(strict_types=1);

namespace Drupal\agency\Correction;

/**
 * Carries an allowlisted public reason without correction payload.
 */
final class CorrectionRefusal extends \RuntimeException {

  /**
   * Stable reasons, including the ontology's declared denial reasons.
   */
  public const REASONS = [
    'forbidden',
    'invalid',
    'timeout',
    'not_found',
    'unavailable',
    'failed',
    'not_record_subject',
    'correction_mismatch',
    'already_resolved',
  ];

  /**
   * Stable refusal reason, without diagnostic payload.
   */
  public readonly string $reason;

  public function __construct(string $reason) {
    $this->reason = in_array($reason, self::REASONS, TRUE) ? $reason : 'failed';
    parent::__construct($this->reason);
  }

}
