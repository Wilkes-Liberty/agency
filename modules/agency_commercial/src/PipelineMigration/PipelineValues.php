<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency_commercial\Exception\CommercialRefusal;

/**
 * Closed source-to-native field mapping for private pipeline history.
 *
 * @internal
 */
final class PipelineValues {

  private const COMMON = [
    'id' => 'id',
    'uuid' => 'uuid',
    'revision_id' => 'revision_id',
    'revision_default' => 'revision_default',
    'revision_created' => 'revision_created',
    'revision_user' => 'revision_user',
    'revision_log_message' => 'revision_log_message',
    'created' => 'created',
    'changed' => 'changed',
  ];

  /**
   * Every source field has one explicit native owner.
   */
  public static function names(string $type): array {
    $names = self::COMMON + match ($type) {
      'crm_opportunity' => [
        'title' => 'title',
        'stage' => 'stage',
        'contact' => 'contact',
        'organization_name' => 'organization_name',
        'owner' => 'owner_uid',
        'source' => 'source',
        'next_action' => 'next_action',
        'next_action_at' => 'next_action_at',
        'expected_close_date' => 'expected_close_date',
        'jira_keys' => 'external_keys',
        'vault_path' => 'reference_path',
        'won_client' => 'won_client',
        'sow_document' => 'document',
        'sow_revision' => 'document_revision',
        'outcome_reason' => 'outcome_reason',
        'previous_opportunity' => 'previous_opportunity',
        'first_touch' => 'first_touch',
        'converting_touch' => 'converting_touch',
        'content_context' => 'content_context',
        'originating_content' => 'originating_content',
      ],
      'crm_activity' => [
        'opportunity' => 'opportunity_id',
        'client_user' => 'client_user',
        'type' => 'kind',
        'summary' => 'summary',
        'occurred_at' => 'occurred_at',
        'created_by' => 'created_by',
        'external_reference' => 'external_reference',
        'idempotency_key' => 'idempotency_key',
        'intake_touch' => 'intake_touch',
        'content_context' => 'content_context',
      ],
      default => throw new CommercialRefusal('pipeline_source_type_unreviewed'),
    };
    ksort($names);
    return $names;
  }

  /**
   * Rejects PHP date normalization and preserves canonical UTC seconds.
   */
  public static function epoch(mixed $value): ?int {
    if ($value === NULL) {
      return NULL;
    }
    return self::date($value, FALSE)->getTimestamp();
  }

  /**
   * Validates a source date without changing its string representation.
   */
  public static function assertDate(mixed $value, bool $calendar): void {
    if ($value !== NULL) {
      self::date($value, $calendar);
    }
  }

  /**
   * Reverses a stored occurrence without narrowing its supported year range.
   */
  public static function utc(mixed $value): ?string {
    if ($value === NULL) {
      return NULL;
    }
    if (PHP_INT_SIZE < 8 || !is_int($value) || $value < -62135596800 || $value > 253402300799) {
      throw new CommercialRefusal('pipeline_occurrence_invalid');
    }
    return (new \DateTimeImmutable('@' . $value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s');
  }

  /**
   * Restores item shape only when it cannot hide an actual nonempty value.
   */
  public static function shape(array $items, int $count, string $property): array {
    if ($count === 0) {
      foreach ($items as $item) {
        if (!is_array($item) || array_filter($item, static fn($value): bool => $value !== NULL) !== []) {
          throw new CommercialRefusal('pipeline_native_extra_value');
        }
      }
      return [];
    }
    if ($items === [] && $count === 1) {
      return [[$property => NULL]];
    }
    if (!array_is_list($items) || count($items) !== $count) {
      throw new CommercialRefusal('pipeline_native_shape_changed');
    }
    foreach ($items as $item) {
      if (!is_array($item) || array_keys($item) !== [$property]) {
        throw new CommercialRefusal('pipeline_native_shape_changed');
      }
    }
    return $items;
  }

  /**
   * Uses exact format round-trips instead of permissive date construction.
   */
  private static function date(mixed $value, bool $calendar): \DateTimeImmutable {
    $pattern = $calendar ? '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D' : '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}$/D';
    $format = $calendar ? 'Y-m-d' : 'Y-m-d\TH:i:s';
    if (PHP_INT_SIZE < 8 || !is_string($value) || !preg_match($pattern, $value) || str_starts_with($value, '0000-')) {
      throw new CommercialRefusal('pipeline_date_invalid');
    }
    $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
    $errors = \DateTimeImmutable::getLastErrors();
    if ($date === FALSE || ($errors !== FALSE && ($errors['warning_count'] || $errors['error_count'])) || $date->format($format) !== $value) {
      throw new CommercialRefusal('pipeline_date_invalid');
    }
    return $date;
  }

}
