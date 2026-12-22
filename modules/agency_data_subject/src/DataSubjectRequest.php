<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject;

use Drupal\agency_commercial\ContactEmail;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_data_subject\Exception\DataSubjectRefusal;
use Drupal\Component\Uuid\Uuid;

/**
 * One validated request: a tenant, normalized identifiers and a reference.
 *
 * Identifiers are used for matching only. They are never stored in receipts,
 * logged or included in exception messages.
 */
final class DataSubjectRequest {

  /**
   * Allowed request reference shape.
   */
  private const REFERENCE = '/^[A-Za-z0-9][A-Za-z0-9._:#\/-]{0,127}$/';

  private function __construct(
    public readonly string $tenant,
    public readonly ?string $email,
    public readonly ?string $phone,
    public readonly string $reference,
  ) {}

  /**
   * Validates and normalizes operator input.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param string|null $email
   *   Email address, compared case-insensitively after NFC normalization.
   * @param string|null $phone
   *   Phone number in any format readable in the region.
   * @param string $reference
   *   Optional request reference, such as a ticket number. It must not
   *   contain an email address or the phone number searched for.
   * @param string $region
   *   Region used to read national-format phone numbers.
   */
  public static function create(string $tenant, ?string $email, ?string $phone, string $reference, string $region): self {
    if (!Uuid::isValid($tenant)) {
      throw new DataSubjectRefusal('tenant_invalid');
    }
    $email = $email === NULL || trim($email) === '' ? NULL : $email;
    $phone = $phone === NULL || trim($phone) === '' ? NULL : $phone;
    if ($email === NULL && $phone === NULL) {
      throw new DataSubjectRefusal('identifier_required');
    }
    $key = NULL;
    if ($email !== NULL) {
      try {
        $key = strlen($email) <= 1024 ? ContactEmail::key($email) : '';
      }
      catch (\InvalidArgumentException) {
        $key = '';
      }
      if (substr_count($key, '@') !== 1 || str_starts_with($key, '@') || str_ends_with($key, '@')) {
        throw new DataSubjectRefusal('email_invalid');
      }
    }
    $e164 = NULL;
    if ($phone !== NULL) {
      $e164 = strlen($phone) <= 64 ? PhoneDerivation::normalize($phone, $region) : NULL;
      if ($e164 === NULL) {
        throw new DataSubjectRefusal('phone_invalid');
      }
    }
    if ($reference !== '') {
      $digits = preg_replace('/\D/', '', $reference) ?? '';
      if (preg_match(self::REFERENCE, $reference) !== 1
        || ($e164 !== NULL && $digits !== '' && str_contains($digits, substr($e164, -7)))
        || ($e164 !== NULL && PhoneDerivation::normalize($reference, $region) === $e164)) {
        throw new DataSubjectRefusal('reference_invalid');
      }
    }
    return new self($tenant, $key, $e164, $reference);
  }

  /**
   * Reports whether a value has the allowed reference shape.
   */
  public static function isReference(string $value): bool {
    return preg_match(self::REFERENCE, $value) === 1;
  }

  /**
   * Lists the identifier kinds supplied, for receipts.
   *
   * @return list<string>
   *   email and/or phone.
   */
  public function kinds(): array {
    return array_values(array_filter([
      $this->email !== NULL ? 'email' : NULL,
      $this->phone !== NULL ? 'phone' : NULL,
    ]));
  }

}
