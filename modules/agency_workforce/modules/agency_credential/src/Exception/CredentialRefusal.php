<?php

declare(strict_types=1);

namespace Drupal\agency_credential\Exception;

/**
 * Carries an allowlisted public reason without credential payload.
 */
final class CredentialRefusal extends \RuntimeException {

  /**
   * Reasons a caller may see. Anything else is reported as failed.
   */
  public const REASONS = [
    'forbidden',
    'invalid',
    'timeout',
    'not_found',
    'collision',
    'conflict',
    'self_verification_denied',
    'evidence_digest_stale',
    'authoritative_reference_required',
    'failed',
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
