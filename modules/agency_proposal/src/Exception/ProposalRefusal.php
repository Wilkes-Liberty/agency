<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Exception;

/**
 * Carries an allowlisted public reason without proposal payload.
 */
final class ProposalRefusal extends \RuntimeException {

  /**
   * Reasons a proposal action may report.
   *
   * The last three are the submitResponse criterion denial reasons.
   */
  public const REASONS = [
    'forbidden',
    'invalid',
    'timeout',
    'not_found',
    'collision',
    'conflict',
    'stale',
    'failed',
    'self_approval_denied',
    'mandatory_requirement_uncovered',
    'deadline_passed_without_reason',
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
