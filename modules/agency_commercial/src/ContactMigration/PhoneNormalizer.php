<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Config\ConfigFactoryInterface;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * The single rule for reading and normalizing contact phone numbers.
 *
 * Input validation, contact saves, the E.164 backfill and organization
 * commerce writes all use this service. A number is readable when it parses
 * in the phone region and has a possible length for its country. Only a
 * readable number has an E.164 form; any other value has none.
 *
 * The region is read from configuration on every call, so a changed setting
 * applies to the next save without rebuilding field definitions.
 */
final class PhoneNormalizer {

  /**
   * The service ID.
   */
  public const SERVICE = 'agency_commercial.phone_normalizer';

  /**
   * Configuration that holds the contact phone policy.
   */
  public const CONFIG = 'agency_commercial.phone';

  /**
   * Region used when neither Agency nor the site names a supported country.
   */
  public const FALLBACK = 'US';

  /**
   * Constructs the normalizer.
   *
   * Without configuration, as outside a booted Drupal, the defaults apply:
   * the United States region, and input is checked.
   */
  public function __construct(
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
  ) {}

  /**
   * Returns the service, or a fallback outside a booted Drupal.
   */
  public static function instance(): self {
    if (\Drupal::hasContainer() && \Drupal::hasService(self::SERVICE)) {
      $service = \Drupal::service(self::SERVICE);
      if ($service instanceof self) {
        return $service;
      }
    }
    return new self();
  }

  /**
   * Returns the region used to read numbers typed without a country code.
   *
   * Order: the Agency setting, then the site's default country, then the
   * United States. A region the phone library does not support is skipped.
   */
  public function region(): string {
    return $this->configuredRegion() ?? $this->siteRegion() ?? self::FALLBACK;
  }

  /**
   * Returns the site's default country when the phone library supports it.
   */
  public function siteRegion(): ?string {
    $region = $this->setting('system.date', 'country.default');
    return self::supported($region) ? $region : NULL;
  }

  /**
   * Reports whether new or changed phone input is checked.
   *
   * Missing configuration validates, so a site without the setting fails
   * closed.
   */
  public function validatesInput(): bool {
    return $this->setting(self::CONFIG, 'validate_changed_input') !== FALSE;
  }

  /**
   * Returns the E.164 form of a phone, or NULL when it cannot be read.
   */
  public function normalize(?string $phone, ?string $region = NULL): ?string {
    return $phone === NULL ? NULL : self::e164($phone, $region ?? $this->region());
  }

  /**
   * Reports whether a phone can be read as a phone number.
   */
  public function readable(string $phone, ?string $region = NULL): bool {
    return $this->normalize($phone, $region) !== NULL;
  }

  /**
   * Returns an example number for messages, in international format.
   *
   * Uses the phone region, then the site's country, then the United States.
   */
  public function example(?string $region = NULL): string {
    $util = PhoneNumberUtil::getInstance();
    foreach ([$region ?? $this->region(), $this->siteRegion(), self::FALLBACK] as $candidate) {
      $example = $candidate === NULL ? NULL : $util->getExampleNumber($candidate);
      if ($example !== NULL) {
        return $util->format($example, PhoneNumberFormat::INTERNATIONAL);
      }
    }
    return '+1 201-555-0123';
  }

  /**
   * Returns the E.164 form of a phone read in a region, or NULL.
   *
   * The number must parse and have a possible length. A value such as "123"
   * parses in the United States but is not a possible number, so it has no
   * E.164 form.
   */
  public static function e164(string $phone, string $region): ?string {
    if (trim($phone) === '') {
      return NULL;
    }
    $util = PhoneNumberUtil::getInstance();
    try {
      $number = $util->parse($phone, $region);
    }
    catch (NumberParseException) {
      return NULL;
    }
    return $util->isPossibleNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : NULL;
  }

  /**
   * Reports whether a value is a region code the phone library supports.
   */
  public static function supported(mixed $region): bool {
    return is_string($region) && in_array($region, self::regions(), TRUE);
  }

  /**
   * Returns the supported region codes, sorted.
   *
   * @return list<string>
   *   ISO 3166-1 alpha-2 codes that have a country calling code.
   */
  public static function regions(): array {
    static $regions = NULL;
    if ($regions === NULL) {
      $regions = PhoneNumberUtil::getInstance()->getSupportedRegions();
      sort($regions);
    }
    return $regions;
  }

  /**
   * Returns the allowed values of the default_region setting.
   *
   * @return list<string>
   *   An empty string, meaning the site's country, and each supported region.
   */
  public static function regionChoices(): array {
    return ['', ...self::regions()];
  }

  /**
   * Returns the configured Agency region when it is supported.
   */
  private function configuredRegion(): ?string {
    $region = $this->setting(self::CONFIG, 'default_region');
    return self::supported($region) ? $region : NULL;
  }

  /**
   * Reads one configuration value, or NULL without configuration.
   */
  private function setting(string $name, string $key): mixed {
    return $this->configFactory?->get($name)->get($key);
  }

}
