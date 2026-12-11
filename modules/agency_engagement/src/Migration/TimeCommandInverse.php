<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Migration;

/**
 * Proves native private-time command receipts for inverse qualification.
 *
 * Retained command rows store only the input digest and minimized result. A
 * later inverse or rollback proof must rehash the exact command input and
 * confirm the stored result still round-trips without inventing private body
 * fields.
 *
 * @internal
 */
final class TimeCommandInverse {

  /**
   * Fingerprints command input exactly as TimeCommandSession records it.
   *
   * @param array<int|string, mixed> $input
   *   Closed command arguments in their original order.
   */
  public static function digest(array $input): string {
    return hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
  }

  /**
   * Encodes a minimized receipt so later reads replay the exact array.
   *
   * @param array<string, mixed> $result
   *   Identity-only command receipt.
   *
   * @return array{encoded: string, result: array<string, mixed>}
   *   Stored JSON and the decoded replay value.
   */
  public static function encodeResult(array $result): array {
    $encoded = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 16);
    $replay = json_decode($encoded, TRUE, 16, JSON_THROW_ON_ERROR);
    if (!is_array($replay) || $replay !== $result) {
      throw new \UnexpectedValueException('Private time receipt cannot replay exactly.');
    }
    return ['encoded' => $encoded, 'result' => $replay];
  }

  /**
   * Refuses unless a retained command row matches scope, input and result.
   *
   * @param array<string, mixed> $row
   *   Stored agency_time_command fields.
   * @param string $operation
   *   Closed operation name.
   * @param string $key
   *   Opaque retry key.
   * @param array<int|string, mixed> $input
   *   Exact original command arguments.
   * @param array<string, mixed> $result
   *   Expected minimized receipt.
   */
  public static function prove(array $row, string $operation, string $key, array $input, array $result): void {
    if (($row['operation'] ?? NULL) !== $operation || ($row['retry_key'] ?? NULL) !== $key) {
      throw new \UnexpectedValueException('time_command_inverse_scope');
    }
    if (!is_string($row['digest'] ?? NULL) || !hash_equals($row['digest'], self::digest($input))) {
      throw new \UnexpectedValueException('time_command_inverse_digest');
    }
    $encoded = self::encodeResult($result)['encoded'];
    if (!is_string($row['result'] ?? NULL) || $row['result'] !== $encoded) {
      throw new \UnexpectedValueException('time_command_inverse_result');
    }
  }

}
