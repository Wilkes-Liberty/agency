<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency_availability\Exception\AvailabilityRefusal;

/**
 * Exact decimal hours for offer capacity and hold quantities.
 *
 * Values have at most 15 whole and 4 fractional digits. Sums and
 * comparisons use whole and fractional integer parts, so no float rounding
 * decides whether a hold fits.
 */
final class Hours {

  /**
   * Validates and returns a positive number of hours as given.
   *
   * @param mixed $value
   *   An integer or a decimal string.
   */
  public static function canonical(mixed $value): string {
    if (is_int($value)) {
      $raw = (string) $value;
    }
    elseif (is_string($value)) {
      $raw = $value;
    }
    else {
      throw new AvailabilityRefusal('invalid');
    }
    if (!preg_match('/^\d{1,15}(\.\d{1,4})?$/', $raw)
      || preg_match('/^0+(\.0+)?$/', $raw)) {
      throw new AvailabilityRefusal('invalid');
    }
    return $raw;
  }

  /**
   * Adds hours.
   *
   * @param list<string> $values
   *   Stored or canonical decimal hours.
   *
   * @return array{0: int, 1: int}
   *   Whole hours and ten-thousandths.
   */
  public static function sum(array $values): array {
    $whole = 0;
    $fraction = 0;
    foreach ($values as $value) {
      [$w, $f] = self::parts($value);
      $whole += $w;
      $fraction += $f;
    }
    return [$whole + intdiv($fraction, 10000), $fraction % 10000];
  }

  /**
   * Whether a sum of hours is greater than a limit.
   *
   * @param array{0: int, 1: int} $sum
   *   A result of sum().
   * @param string $limit
   *   Stored or canonical decimal hours.
   */
  public static function exceeds(array $sum, string $limit): bool {
    return $sum > self::parts($limit);
  }

  /**
   * Formats a sum as a decimal string.
   *
   * @param array{0: int, 1: int} $sum
   *   A result of sum().
   */
  public static function format(array $sum): string {
    $fraction = rtrim(str_pad((string) $sum[1], 4, '0', STR_PAD_LEFT), '0');
    return $sum[0] . ($fraction === '' ? '' : '.' . $fraction);
  }

  /**
   * Splits decimal hours into whole hours and ten-thousandths.
   *
   * @return array{0: int, 1: int}
   *   Whole hours and ten-thousandths.
   */
  private static function parts(string $value): array {
    [$whole, $fraction] = explode('.', $value . '.', 3);
    return [(int) $whole, (int) str_pad(substr($fraction, 0, 4), 4, '0')];
  }

}
