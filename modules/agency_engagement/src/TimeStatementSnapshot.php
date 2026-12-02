<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Freezes public work quantities without inferring invoices or settlement.
 *
 * Callers supply fresh locked and authorized approved entry projections from
 * one verified client identity. Persistence, localized prose and PDF rendering
 * stay with the host. This projection itself conveys no authority.
 */
final class TimeStatementSnapshot {

  /**
   * Validates optional time-budget provenance before any command mutation.
   */
  public static function validateBudget(?int $includedSeconds, string $budgetReference): void {
    if (($includedSeconds !== NULL && ($includedSeconds < 0 || $includedSeconds > 315360000 || trim($budgetReference) === ''))
      || mb_strlen($budgetReference) > 255) {
      throw new \InvalidArgumentException('Use bounded time-budget provenance.');
    }
  }

  /**
   * Preserves first-seen group order and entry order within each group.
   *
   * Each line contains only id, revision, engagement, title, public_summary,
   * seconds and date. Zero seconds and negative budget balances stay exact.
   */
  public static function snapshot(array $entries, ?int $includedSeconds, string $budgetReference): array {
    self::validateBudget($includedSeconds, $budgetReference);
    if (!array_is_list($entries) || $entries === [] || count($entries) > 100) {
      throw new \InvalidArgumentException('Use one to 100 public entry projections.');
    }
    $groups = $seen = [];
    $used = 0;
    $keys = ['id', 'revision', 'engagement', 'title', 'public_summary', 'seconds', 'date'];
    foreach ($entries as $entry) {
      if (!is_array($entry) || count($entry) !== count($keys) || array_diff(array_keys($entry), $keys)
        || !is_int($entry['id'] ?? NULL) || $entry['id'] < 1
        || !is_int($entry['revision'] ?? NULL) || $entry['revision'] < 1
        || !is_int($entry['engagement'] ?? NULL) || $entry['engagement'] < 1
        || !is_int($entry['seconds'] ?? NULL) || $entry['seconds'] < 0 || $entry['seconds'] > 604800
        || !is_string($entry['title'] ?? NULL) || !is_string($entry['public_summary'] ?? NULL)
        || !is_string($entry['date'] ?? NULL) || isset($seen[$entry['id']])) {
        throw new \InvalidArgumentException('Use distinct exact public entry revisions.');
      }
      if (trim($entry['public_summary']) === '') {
        throw new \DomainException('Approved work needs an explicit public summary before pinning.');
      }
      $id = $entry['engagement'];
      if (isset($groups[$id]) && $groups[$id]['title'] !== $entry['title']) {
        throw new \DomainException('Statement work changed during projection.');
      }
      $seen[$entry['id']] = TRUE;
      $groups[$id] ??= ['engagement' => $id, 'title' => $entry['title'], 'lines' => []];
      $groups[$id]['lines'][] = [
        'public_summary' => trim($entry['public_summary']),
        'seconds' => $entry['seconds'],
        'date' => $entry['date'],
      ];
      $used += $entry['seconds'];
    }
    return [
      'groups' => array_values($groups),
      'used_seconds' => $used,
      'included_seconds' => $includedSeconds,
      'remaining_seconds' => $includedSeconds === NULL ? NULL : $includedSeconds - $used,
      'budget_reference' => $budgetReference,
    ];
  }

}
