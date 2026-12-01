<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Builds an immutable hourly invoice draft from current approved projections.
 *
 * The host locks and authorizes entries and claims in the same transaction that
 * stores the draft, claims and required evidence. This planner owns no storage,
 * identity, localization service or payment execution.
 */
final class TimeInvoiceDraft {

  /**
   * Validates explicit merchant terms without selecting a payment provider.
   */
  public static function validateTerms(array $terms): void {
    if (array_diff(array_keys($terms), [
      'merchant',
      'currency',
      'minor_digits',
      'hourly_rate_minor',
      'rate_reference',
      'locale',
      'timezone',
    ])
      || !is_string($terms['merchant'] ?? NULL) || trim($terms['merchant']) === '' || mb_strlen($terms['merchant']) > 255
      || !is_string($terms['currency'] ?? NULL) || !preg_match('/^[A-Z]{3}$/D', $terms['currency'])
      || !in_array($terms['minor_digits'] ?? NULL, [0, 2, 3], TRUE)
      || !is_int($terms['hourly_rate_minor'] ?? NULL) || $terms['hourly_rate_minor'] < 1 || $terms['hourly_rate_minor'] > 100000000
      || !is_string($terms['rate_reference'] ?? NULL) || trim($terms['rate_reference']) === '' || mb_strlen($terms['rate_reference']) > 255
      || !is_string($terms['locale'] ?? NULL) || trim($terms['locale']) === '' || strlen($terms['locale']) > 255
      || !is_string($terms['timezone'] ?? NULL) || !in_array($terms['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), TRUE)) {
      throw new \InvalidArgumentException('Supply explicit bounded invoice terms.');
    }
  }

  /**
   * Preserves all revision claims and prices exact seconds per public line.
   *
   * Inputs must be fresh, locked host projections: this is not authorization.
   * Claims map each entry ID to its current invoice ID, or NULL when unclaimed.
   * Previous IDs come from the immutable superseded draft, never the requester.
   * The host must verify that draft still owns every claim and retains its
   * engagement and bill-to identity before calling this method.
   */
  public static function snapshot(int $engagement, string $title, string $billTo, array $lines, array $claims, array $terms, ?int $supersedes = NULL, ?array $previousIds = NULL): array {
    self::validateTerms($terms);
    if ($engagement < 1 || !array_is_list($lines) || !$lines || count($lines) > 100
      || ($supersedes !== NULL && $supersedes < 1)
      || (($supersedes === NULL) !== ($previousIds === NULL))) {
      throw new \InvalidArgumentException('Supply bounded invoice lines and revision provenance.');
    }
    $seen = [];
    $priced = [];
    $total = 0;
    foreach ($lines as $line) {
      self::validateLine($line);
      $id = $line['id'];
      if (isset($seen[$id]) || !array_key_exists($id, $claims)
        || ($claims[$id] !== NULL && (!is_int($claims[$id]) || $claims[$id] < 1))) {
        throw new \InvalidArgumentException('Use distinct entries with explicit current claims.');
      }
      $seen[$id] = TRUE;
      if ((!$line['billable'] && $supersedes === NULL)
        || trim($line['public_summary']) === ''
        || $claims[$id] !== $supersedes) {
        throw new \DomainException('Work is already billed or is not eligible.');
      }
      // Bounded seconds and rates keep the product and sum within 64-bit ints.
      $line['amount_minor'] = $line['billable']
        ? intdiv($line['seconds'] * $terms['hourly_rate_minor'] + 1800, 3600)
        : 0;
      $total += $line['amount_minor'];
      $priced[] = $line;
    }
    if ($previousIds !== NULL) {
      if (!array_is_list($previousIds) || count($previousIds) !== count($seen)) {
        throw new \DomainException('A revision must retain every claimed entry.');
      }
      foreach ($previousIds as $id) {
        if (!is_int($id) || !isset($seen[$id])) {
          throw new \DomainException('A revision must retain every claimed entry.');
        }
        unset($seen[$id]);
      }
    }
    usort($priced, static fn(array $a, array $b): int => [
      $a['person'], $a['task'], $a['date'], $a['id'],
    ] <=> [$b['person'], $b['task'], $b['date'], $b['id']]);
    return [
      'state' => 'draft',
      'supersedes' => $supersedes,
      'terms' => $terms,
      'bill_to' => $billTo,
      'groups' => [['engagement' => $engagement, 'title' => $title, 'lines' => $priced]],
      'total_minor' => $total,
      'rounding' => 'nearest_minor_unit_half_up_per_line',
    ];
  }

  /**
   * Rejects extra fields, including private notes and tracker attribution.
   */
  private static function validateLine(mixed $line): void {
    $keys = ['id', 'revision', 'person', 'task', 'date', 'public_summary', 'seconds', 'billable'];
    if (!is_array($line) || count($line) !== count($keys) || array_diff(array_keys($line), $keys)
      || !is_int($line['id'] ?? NULL) || $line['id'] < 1
      || !is_int($line['revision'] ?? NULL) || $line['revision'] < 1
      || !is_int($line['seconds'] ?? NULL) || $line['seconds'] < 1 || $line['seconds'] > 604800
      || !is_bool($line['billable'] ?? NULL)) {
      throw new \InvalidArgumentException('Use exact public entry revisions and bounded seconds.');
    }
    foreach (['person', 'task', 'date', 'public_summary'] as $field) {
      if (!is_string($line[$field] ?? NULL)) {
        throw new \InvalidArgumentException('Use explicit public entry text.');
      }
    }
  }

}
