<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject\Exception;

/**
 * A data-subject operation refused before changing anything.
 *
 * The message is a stable machine reason. It never contains personal values.
 */
final class DataSubjectRefusal extends \RuntimeException {

  /**
   * Reasons a caller may see.
   */
  public const REASONS = [
    'forbidden',
    'tenant_invalid',
    'identifier_required',
    'email_invalid',
    'phone_invalid',
    'reference_invalid',
    'match_limit_exceeded',
    'legal_hold_unavailable',
    'erasure_incomplete',
    'storage_unavailable',
  ];

  public function __construct(string $reason) {
    if (!in_array($reason, self::REASONS, TRUE)) {
      throw new \InvalidArgumentException('Unknown data-subject refusal.');
    }
    parent::__construct($reason);
  }

}
