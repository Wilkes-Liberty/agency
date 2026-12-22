<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

/**
 * Resolves the region used to read phone numbers typed without a prefix.
 *
 * Order: the Agency contact phone setting, then the site's default country,
 * then the United States. Each candidate must be a region the phone library
 * supports. The rule lives in PhoneNormalizer; this class keeps the static
 * entry points for existing callers.
 */
final class PhoneRegion {

  /**
   * Configuration that holds the contact phone policy.
   */
  public const CONFIG = PhoneNormalizer::CONFIG;

  /**
   * Region used when neither Agency nor the site names a country.
   */
  public const FALLBACK = PhoneNormalizer::FALLBACK;

  /**
   * Returns an ISO 3166-1 alpha-2 region code.
   */
  public static function resolve(): string {
    return PhoneNormalizer::instance()->region();
  }

  /**
   * Reports whether new or changed phone input is checked.
   *
   * Missing configuration validates, so a site without the setting fails
   * closed.
   */
  public static function validatesInput(): bool {
    return PhoneNormalizer::instance()->validatesInput();
  }

}
