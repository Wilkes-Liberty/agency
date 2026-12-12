<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;

/**
 * Stores private, write-once attribution evidence for mapped receipt storage.
 *
 * Explicit internal storage mapping only. Source eligibility, provenance
 * normalization, content resolution and delivery remain the caller's
 * responsibility. No default hatch, schema or service is installed.
 */
final class AttributionReceipts {

  /**
   * Context keys reserved for the resolved page snapshot, never dimensions.
   */
  private const RESERVED = [
    'source',
    'label',
    'nid',
    'bundle',
    'path',
    'langcode',
    'vid',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly string $table,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('Invalid attribution storage mapping.');
    }
  }

  /**
   * Joins the receipt transaction without mutating an existing snapshot.
   *
   * @param string $uuid
   *   Opaque receipt identity shared with outbox storage.
   * @param array<string, mixed> $touch
   *   Server-owned first-touch metadata captured at submit.
   * @param array<string, mixed> $content
   *   Resolved page context at submit; empty when unresolved.
   */
  public function record(string $uuid, array $touch, array $content): bool {
    if (!$this->validUuid($uuid)) {
      throw new \InvalidArgumentException('Invalid attribution receipt identity.');
    }
    if (array_key_exists('source_uuid', $touch) && $touch['source_uuid'] !== $uuid) {
      throw new \InvalidArgumentException('Invalid attribution receipt subject.');
    }
    try {
      $fields = [
        'source_uuid' => $uuid,
        'touch' => json_encode($touch, JSON_THROW_ON_ERROR),
        'content' => json_encode($content, JSON_THROW_ON_ERROR),
      ];
    }
    catch (\JsonException) {
      throw new \InvalidArgumentException('Invalid attribution receipt payload.');
    }
    return $this->database->merge($this->table)
      ->keys(['source_uuid' => $uuid])
      ->insertFields($fields)
      ->execute() === Merge::STATUS_INSERT;
  }

  /**
   * Reloads a stored snapshot; missing receipts return empty bags.
   *
   * Old receipts keep unknown context; callers must not invent today's node.
   *
   * @return array{touch: array<string, mixed>, content: array<string, mixed>}
   *   Touch and content bags; empty arrays when the receipt is missing.
   *
   * @phpstan-impure
   */
  public function snapshot(string $uuid): array {
    if (!$this->validUuid($uuid)) {
      throw new \InvalidArgumentException('Invalid attribution receipt identity.');
    }
    $row = $this->database->select($this->table, 'a')
      ->fields('a')
      ->condition('source_uuid', $uuid)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return ['touch' => [], 'content' => []];
    }
    return [
      'touch' => json_decode($row['touch'], TRUE, flags: JSON_THROW_ON_ERROR),
      'content' => json_decode($row['content'], TRUE, flags: JSON_THROW_ON_ERROR),
    ];
  }

  /**
   * Sanitizes site-configured content field dimensions for page context.
   *
   * Each entry maps a context key to a node field and a type: `value`
   * (scalar), `terms` (all referenced terms) or `term` (the first).
   * `bundles` limits a dimension to those node types. Malformed entries
   * and reserved keys are skipped. Host Settings supply the raw map.
   *
   * @param mixed $configured
   *   Raw host configuration; non-arrays yield an empty map.
   *
   * @return array<string, array{field: string, type: string, bundles: list<string>}>
   *   Validated dimension map keyed by context name.
   */
  public static function dimensions(mixed $configured): array {
    $dimensions = [];
    foreach (is_array($configured) ? $configured : [] as $key => $dimension) {
      $dimension = is_array($dimension) ? $dimension + ['bundles' => []] : NULL;
      if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key)
        || in_array($key, self::RESERVED, TRUE)
        || $dimension === NULL
        || array_diff_key($dimension, array_flip(['field', 'type', 'bundles']))
        || !is_string($dimension['field'] ?? NULL)
        || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $dimension['field'])
        || !in_array($dimension['type'] ?? NULL, ['value', 'terms', 'term'], TRUE)
        || !is_array($dimension['bundles'])
        || !array_is_list($dimension['bundles'])
        || array_filter($dimension['bundles'], static fn (mixed $bundle): bool => !is_string($bundle))) {
        continue;
      }
      $dimensions[$key] = [
        'field' => $dimension['field'],
        'type' => $dimension['type'],
        'bundles' => $dimension['bundles'],
      ];
    }
    return $dimensions;
  }

  /**
   * Accepts the same opaque receipt identity used by outbox storage.
   */
  private function validUuid(string $uuid): bool {
    return (bool) preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $uuid);
  }

}
