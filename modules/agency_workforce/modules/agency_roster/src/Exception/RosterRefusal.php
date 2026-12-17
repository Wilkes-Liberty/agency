<?php

declare(strict_types=1);

namespace Drupal\agency_roster\Exception;

/**
 * Carries an allowlisted public reason without participation payload.
 */
final class RosterRefusal extends \RuntimeException {

  /**
   * Denial reason of the joinRoster submission criterion.
   */
  public const NO_APPROVED_RELATIONSHIP = 'no_approved_relationship_or_arrangement';

  /**
   * Stable refusal reason, without diagnostic payload.
   */
  public readonly string $reason;

  public function __construct(string $reason) {
    $this->reason = in_array($reason, [
      'forbidden',
      'invalid',
      'timeout',
      'not_found',
      'collision',
      'stale',
      'invalid_state',
      self::NO_APPROVED_RELATIONSHIP,
      'failed',
    ], TRUE) ? $reason : 'failed';
    parent::__construct($this->reason);
  }

}
