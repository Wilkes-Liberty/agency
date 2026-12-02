<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\PipelineMigration\PipelineValues;

/**
 * Preserves the activity command input contract across native storage transfer.
 *
 * Command names and original-input fingerprints remain independent of native
 * entity field names. Scalar, one-property and single-item form shapes retain
 * their original receipt bytes before translation.
 *
 * @internal
 */
final class ActivityCommandInput {

  /**
   * Translates allowed command values into native fields without new defaults.
   */
  public static function values(array $input, bool $correction = FALSE): array {
    $map = [
      'type' => 'kind',
      'summary' => 'summary',
      'occurred_at' => 'occurred_at',
      'external_reference' => 'external_reference',
    ];
    if (!$correction) {
      $map += ['opportunity' => 'opportunity_id', 'client_user' => 'client_user'];
    }
    if (array_diff(array_keys($input), array_keys($map))) {
      throw new \InvalidArgumentException('activity_field_not_editable');
    }
    $values = [];
    foreach ($input as $field => $raw) {
      $reference = in_array($field, ['opportunity', 'client_user'], TRUE);
      $value = self::one($raw, $reference ? 'target_id' : 'value');
      if ($reference) {
        $value = self::id($value);
      }
      elseif ($field === 'occurred_at') {
        $value = PipelineValues::epoch($value);
      }
      elseif ($value !== NULL && !is_string($value)) {
        throw new \InvalidArgumentException('activity_input_invalid');
      }
      if ($field === 'type' && !isset(Vocabulary::ACTIVITIES[$value ?? ''])) {
        throw new \InvalidArgumentException('activity_kind_invalid');
      }
      if ($field === 'summary' && (!is_string($value) || trim($value) === '' || mb_strlen($value) > 2000)) {
        throw new \InvalidArgumentException('activity_summary_invalid');
      }
      $values[$map[$field]] = $value;
    }
    return $values;
  }

  /**
   * Keeps existing actor-scoped request keys and original-input fingerprints.
   */
  public static function receipt(array $input, int $actor, string $request): array {
    if ($actor < 1 || !preg_match('/^[A-Za-z0-9-]{16,100}$/D', $request)) {
      throw new \InvalidArgumentException('activity_request_invalid');
    }
    // Validate every supplied value before JSON encoding can accept objects.
    self::values($input);
    ksort($input);
    return [
      'request_key' => hash('sha256', $actor . ':' . $request),
      'input_hash' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Accepts one field value without discarding unrecognized properties/items.
   */
  private static function one(mixed $value, string $property): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if ($value === []) {
      return NULL;
    }
    if (array_keys($value) === [$property]) {
      return $value[$property];
    }
    if (array_is_list($value) && count($value) === 1 && is_array($value[0]) && array_keys($value[0]) === [$property]) {
      return $value[0][$property];
    }
    throw new \InvalidArgumentException('activity_input_shape_invalid');
  }

  /**
   * Resolves supported ID representations without truncation or coercion.
   */
  private static function id(mixed $value): ?int {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    if (is_int($value) && $value > 0) {
      return $value;
    }
    if (is_string($value) && ctype_digit($value) && (int) $value > 0
      && (string) (int) $value === ltrim($value, '0')) {
      return (int) $value;
    }
    throw new \InvalidArgumentException('activity_parent_invalid');
  }

}
