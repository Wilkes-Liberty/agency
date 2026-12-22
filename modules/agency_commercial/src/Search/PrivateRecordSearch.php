<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Search;

use Drupal\agency_commercial\Vocabulary;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Bounded private search with current metadata and post-access pagination.
 */
final class PrivateRecordSearch {

  public const PAGE_SIZE = 25;
  public const MAX_PAGE = 20;
  public const MAX_CANDIDATES = 2000;
  private const BATCH_SIZE = 100;

  /**
   * Constructs a private search owner with explicit installed adapters.
   *
   * @param array $recordTypes
   *   Trusted mapped record_type filter values, never request configuration.
   * @param \Closure $authorized
   *   Current search authorization; returns a boolean on every invocation.
   * @param \Closure $fetch
   *   Returns at most limit candidates for keys, filters, offset and limit.
   *   Each has a unique key, an opaque subject and scalar indexed metadata.
   *   Provider errors must throw, not return a successful empty batch.
   * @param \Closure $current
   *   Reloads the subject after invalidating all relevant caches and checks
   *   current entity and source-field access. Returns NULL when hidden, or
   *   entity_type, id and the fixed Metadata::TYPES projection when visible.
   */
  public function __construct(
    private readonly array $recordTypes,
    private readonly \Closure $authorized,
    private readonly \Closure $fetch,
    private readonly \Closure $current,
  ) {}

  /**
   * Returns visible metadata and a next-page flag, never raw totals or facets.
   */
  public function search(string $keys, array $filters = [], int $page = 1): array {
    $this->authorize();
    $keys = trim($keys);
    if (mb_strlen($keys) > 200 || $page < 1 || $page > self::MAX_PAGE) {
      throw new \InvalidArgumentException('Search text or page is outside the supported range.');
    }
    foreach ($filters as $field => $value) {
      $valid = match ($field) {
        'record_type' => in_array($value, $this->recordTypes, TRUE),
        'stage' => is_string($value) && array_key_exists($value, Vocabulary::STAGES),
        'owner', 'changed_after', 'next_action_before' => is_int($value) && $value > 0,
        default => FALSE,
      };
      if (!$valid) {
        throw new \InvalidArgumentException('Unsupported CRM search filter.');
      }
    }
    $skip = ($page - 1) * self::PAGE_SIZE;
    $hits = $seen = [];
    for ($offset = 0; $offset < self::MAX_CANDIDATES; $offset += self::BATCH_SIZE) {
      $items = ($this->fetch)($keys, $filters, $offset, self::BATCH_SIZE);
      if (!is_array($items) || count($items) > self::BATCH_SIZE) {
        throw new \LengthException('Private search provider exceeded its candidate bound.');
      }
      $this->authorize();
      foreach ($items as $item) {
        if (!is_array($item) || !is_string($item['key'] ?? NULL) || $item['key'] === ''
          || !is_array($item['indexed'] ?? NULL) || !array_key_exists('subject', $item)) {
          throw new \UnexpectedValueException('Malformed private search candidate.');
        }
        if (isset($seen[$item['key']])) {
          continue;
        }
        $seen[$item['key']] = TRUE;
        $this->authorize();
        $hit = ($this->current)($item['subject']);
        if (!is_array($hit) || !$this->matches($item['indexed'], $hit)) {
          continue;
        }
        if ($skip > 0) {
          $skip--;
          continue;
        }
        if (count($hits) === self::PAGE_SIZE) {
          $this->authorize();
          return ['hits' => $hits, 'has_more' => $page < self::MAX_PAGE];
        }
        $hits[] = array_intersect_key($hit, Metadata::TYPES + ['entity_type' => '', 'id' => '']);
      }
      if (count($items) < self::BATCH_SIZE) {
        break;
      }
    }
    $this->authorize();
    return ['hits' => $hits, 'has_more' => FALSE];
  }

  /**
   * Current field authority must confirm every indexed matching property.
   */
  private function matches(array $indexed, array $current): bool {
    if (!is_string($current['entity_type'] ?? NULL) || !is_string($current['id'] ?? NULL)
      || $current['entity_type'] === '' || $current['id'] === '') {
      return FALSE;
    }
    if (array_diff_key($indexed, Metadata::TYPES)
      || !in_array($current['record_type'] ?? NULL, $this->recordTypes, TRUE)) {
      return FALSE;
    }
    foreach (Metadata::TYPES as $name => $type) {
      if (!is_scalar($current[$name] ?? NULL) || !is_scalar($indexed[$name] ?? NULL)
        || (string) $current[$name] !== (string) $indexed[$name]) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Refuses partial results after current search authority is withdrawn.
   */
  private function authorize(): void {
    if (($this->authorized)() !== TRUE) {
      throw new AccessDeniedHttpException();
    }
  }

}
