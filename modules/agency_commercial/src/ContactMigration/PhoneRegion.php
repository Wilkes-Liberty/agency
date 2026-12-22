<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

/**
 * Resolves the region used to read phone numbers typed without a prefix.
 *
 * Order: the Agency contact phone setting, then the site's default country,
 * then the United States. The settings form explains the fallback.
 */
final class PhoneRegion {

  /**
   * Configuration that holds the contact phone policy.
   */
  public const CONFIG = 'agency_commercial.phone';

  /**
   * Region used when neither Agency nor the site names a country.
   */
  public const FALLBACK = 'US';

  /**
   * Returns an ISO 3166-1 alpha-2 region code.
   */
  public static function resolve(): string {
    if (!\Drupal::hasContainer()) {
      return self::FALLBACK;
    }
    $factory = \Drupal::configFactory();
    foreach ([
      $factory->get(self::CONFIG)->get('default_region'),
      $factory->get('system.date')->get('country.default'),
    ] as $region) {
      if (is_string($region) && preg_match('/^[A-Z]{2}$/D', $region)) {
        return $region;
      }
    }
    return self::FALLBACK;
  }

  /**
   * Reports whether new or changed phone input is checked.
   *
   * Missing configuration validates, so a site without the setting fails
   * closed.
   */
  public static function validatesInput(): bool {
    if (!\Drupal::hasContainer()) {
      return TRUE;
    }
    return \Drupal::config(self::CONFIG)->get('validate_changed_input') !== FALSE;
  }

}
