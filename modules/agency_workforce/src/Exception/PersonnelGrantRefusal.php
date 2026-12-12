<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\Exception;

/**
 * Stable personnel-grant refusal codes without provider or subject text.
 */
final class PersonnelGrantRefusal extends \RuntimeException {

  /**
   * An allowlisted code, never arbitrary adapter exception text.
   */
  public readonly string $reason;

  public function __construct(string $reason) {
    $this->reason = in_array($reason, [
      'configuration', 'transaction_boundary', 'invalid_grant', 'collision',
      'enrollment', 'evidence', 'disposition', 'coverage', 'failed',
    ], TRUE) ? $reason : 'failed';
    parent::__construct($this->reason);
  }

}
