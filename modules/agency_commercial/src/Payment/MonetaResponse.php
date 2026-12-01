<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Payment;

/**
 * Moneta wire adapter without credentials, network or settlement authority.
 */
final class MonetaResponse {

  private const CONFLICTS = ['ineligible', 'idempotency_conflict'];

  /**
   * Validates a bounded transport response against the exact sent instruction.
   *
   * No arbitrary remote body fields or error messages become stored outcomes.
   */
  public function response(int $status, array $body, array $claim): array {
    $obligation = $body['obligationId'] ?? NULL;
    $version = $body['version'] ?? NULL;
    $valid = is_string($obligation)
      && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $obligation)
      && is_int($version) && $version >= 1 && $version <= 2147483647
      && isset($claim['id'], $claim['version'])
      && ($body['instructionId'] ?? NULL) === $claim['id']
      && ($body['instructionVersion'] ?? NULL) === $claim['version'];
    $outcome = $this->outcome([
      'http_status' => $status,
      'error' => $body['error'] ?? NULL,
      'obligation_valid' => $valid,
    ]);
    $accepted = $outcome['state'] === 'accepted';
    return $outcome + [
      'obligation_id' => $accepted ? $obligation : NULL,
      'obligation_version' => $accepted ? $version : NULL,
    ];
  }

  /**
   * Maps a scripted payment response onto a dispatch outcome.
   *
   * @param array<string, mixed> $facts
   *   Host adapter facts after the claim.
   *
   * @return array{state: string, reason: ?string}
   *   Recorded outcome. Retryable 404 stays failed, not refused.
   */
  public function outcome(array $facts): array {
    $status = $facts['http_status'] ?? NULL;
    $code = $facts['error'] ?? NULL;
    if ($status === 200 && ($facts['obligation_valid'] ?? FALSE) === TRUE) {
      return ['state' => 'accepted', 'reason' => NULL];
    }
    if ($status === 200) {
      return ['state' => 'uncertain', 'reason' => 'unrecognized_response'];
    }
    if ($status === 400) {
      return ['state' => 'refused', 'reason' => 'fault_invalid_request'];
    }
    if ($status === 401) {
      return ['state' => 'failed', 'reason' => 'issuer_unauthorized'];
    }
    if ($status === 404) {
      return ['state' => 'failed', 'reason' => 'not_found_or_denied'];
    }
    if ($status === 409 && is_string($code) && in_array($code, self::CONFLICTS, TRUE)) {
      return ['state' => 'refused', 'reason' => $code];
    }
    if (is_int($status)) {
      return ['state' => 'uncertain', 'reason' => 'http_' . $status];
    }
    return ['state' => 'uncertain', 'reason' => 'transport'];
  }

}
