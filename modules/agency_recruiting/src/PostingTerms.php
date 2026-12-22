<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting;

/**
 * Optional internal requisition and complete candidate compensation terms.
 *
 * Currency validation checks the three-letter code format. No currency or
 * period is inferred. Publication policy decides when compensation is needed.
 */
final readonly class PostingTerms {

  /**
   * Minimum candidate pay in decimal units with two fractional digits.
   */
  public ?string $minimum;

  /**
   * Maximum candidate pay in decimal units with two fractional digits.
   */
  public ?string $maximum;

  /**
   * Accepts either a complete range or four absent compensation fields.
   */
  public function __construct(
    public ?string $requisitionId = NULL,
    ?string $minimum = NULL,
    ?string $maximum = NULL,
    public ?string $currency = NULL,
    public ?string $period = NULL,
  ) {
    if ($requisitionId !== NULL && (!preg_match('/^[\x20-\x7E]{1,64}$/D', $requisitionId) || trim($requisitionId) === '')) {
      throw new \InvalidArgumentException('Invalid requisition identifier.');
    }
    if ($minimum === NULL && $maximum === NULL && $currency === NULL && $period === NULL) {
      $this->minimum = NULL;
      $this->maximum = NULL;
      return;
    }
    if ($minimum === NULL || $maximum === NULL || $currency === NULL || $period === NULL) {
      throw new \InvalidArgumentException('Incomplete compensation terms.');
    }
    if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
      throw new \InvalidArgumentException('Invalid compensation currency.');
    }
    if (!in_array($period, ['HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR'], TRUE)) {
      throw new \InvalidArgumentException('Invalid compensation period.');
    }
    $this->minimum = self::amount($minimum);
    $this->maximum = self::amount($maximum);
    // Align both decimal points for an exact digit comparison.
    if (strcmp(str_pad($this->minimum, 13, '0', STR_PAD_LEFT), str_pad($this->maximum, 13, '0', STR_PAD_LEFT)) > 0) {
      throw new \InvalidArgumentException('Maximum compensation is below the minimum.');
    }
  }

  /**
   * Whether the posting specifies a candidate compensation range.
   */
  public function hasCompensation(): bool {
    return $this->minimum !== NULL;
  }

  /**
   * Formats a nonnegative decimal(12, 2) without rounding or float conversion.
   */
  private static function amount(string $amount): string {
    if (!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', $amount, $parts)) {
      throw new \InvalidArgumentException('Invalid compensation amount.');
    }
    $whole = ltrim($parts[1], '0');
    return ($whole === '' ? '0' : $whole) . '.' . str_pad($parts[2] ?? '', 2, '0');
  }

}
