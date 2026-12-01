<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

/**
 * Bounded outcome contract shared by payment adapters and durable dispatch.
 *
 * Accepted means an obligation was accepted, never that funds have settled.
 * Reasons are a closed vocabulary, not provider messages or credential data.
 * Existing reason codes remain readable and writable for compatibility.
 */
final class InstructionOutcome {

  /**
   * Accepts only the bounded transport result, never arbitrary response data.
   *
   * @phpstan-assert array{state: string, reason: ?string, obligation_id: ?string, obligation_version: ?int} $outcome
   */
  public static function validate(array $outcome): void {
    $fields = ['state', 'reason', 'obligation_id', 'obligation_version'];
    if (count($outcome) !== count($fields) || array_diff($fields, array_keys($outcome))
      || !in_array($outcome['state'], ['accepted', 'refused', 'failed', 'uncertain'], TRUE)) {
      throw new \LogicException('invalid_outcome');
    }
    if ($outcome['state'] === 'accepted') {
      if ($outcome['reason'] !== NULL || !is_string($outcome['obligation_id'])
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $outcome['obligation_id'])
        || !is_int($outcome['obligation_version']) || $outcome['obligation_version'] < 1
        || $outcome['obligation_version'] > 2147483647) {
        throw new \LogicException('invalid_outcome');
      }
    }
    elseif (!is_string($outcome['reason'])
      || (!in_array($outcome['reason'], [
        'internal', 'transport', 'token_unavailable', 'token_refused',
        'token_invalid', 'issuer_unauthorized', 'not_found_or_denied',
        'fault_invalid_request', 'ineligible', 'idempotency_conflict',
        'unrecognized_response',
      ], TRUE) && !preg_match('/^http_[1-5][0-9]{2}$/D', $outcome['reason']))
      || $outcome['obligation_id'] !== NULL || $outcome['obligation_version'] !== NULL) {
      throw new \LogicException('invalid_outcome');
    }
  }

}
