<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting;

use Drupal\agency_recruiting\Access\PostingWindow;

/**
 * Converts inclusive calendar dates supplied by a recruiting adapter.
 */
final class ApplicationWindow {

  /**
   * Returns NULL for an invalid date, even if a deadline is optional.
   *
   * Only NULL and the empty string represent an absent date. The caller
   * must supply the site's timezone and a trusted posting policy.
   */
  public static function fromLocalDate(
    string $uuid,
    int $revision,
    string $status,
    string $hiringStatus,
    ?string $date,
    \DateTimeZone $timezone,
    bool $deadlineRequired = TRUE,
  ): ?PostingWindow {
    $deadline = NULL;
    if ($date !== NULL && $date !== '') {
      if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)) {
        return NULL;
      }
      $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
      if (!$day || $day->format('Y-m-d') !== $date) {
        return NULL;
      }
      // Advance by a local calendar day, including across offset changes.
      $deadline = $day->modify('tomorrow')->getTimestamp();
      // Zero represents a missing deadline in the posting policy.
      if ($deadline <= 0) {
        return NULL;
      }
    }
    return new PostingWindow($uuid, $revision, $status, $hiringStatus, $deadline, $deadlineRequired);
  }

}
