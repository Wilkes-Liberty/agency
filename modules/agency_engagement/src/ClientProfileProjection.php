<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Allowlisted client-profile feed scalars for the portal commercial feed.
 *
 * Distinct from the person own-profile feed. Host GraphQL, OIDC and Profile
 * loads stay on the adapter. Tax, address, contact, instruments,
 * opportunities, invitation and payment-engine fields stay unread.
 */
final class ClientProfileProjection {

  /**
   * GraphQL field keys this projection may emit (excluding identity status).
   */
  public const KEYS = [
    'companyName',
    'tier',
    'accountManager',
    'accountNumber',
    'billingLegalName',
    'paymentMethodLabel',
  ];

  /**
   * Machine values of client tier that may leave the feed.
   */
  private const TIERS = ['a', 'b', 'c'];

  /**
   * Keys that must never appear on a clientProfile feed.
   */
  public const FORBIDDEN = [
    'opportunity',
    'invitation',
    'taxId',
    'payUrl',
    'paymentUrl',
    'balance',
    'hourly_rate_minor',
    'rate_reference',
    'discovery',
    'workspace',
    'PaymentIntent',
    'obligation',
  ];

  /**
   * Null profile summary used when identity or the record is absent.
   *
   * @return array<string, null>
   *   Exactly the ratified keys, all null.
   */
  public static function empty(): array {
    return [
      'companyName' => NULL,
      'tier' => NULL,
      'accountManager' => NULL,
    ] + CommercialAccountProjection::empty();
  }

  /**
   * Maps one caller-supplied record to the ratified client-profile scalars.
   *
   * Missing fields and blank values are null. Unknown tiers and payment
   * methods do not pass through. Extra keys on the record are unread.
   *
   * @param array<string, mixed>|null $record
   *   Scalar fields from the host adapter. NULL is an empty projection.
   *
   * @return array<string, mixed>
   *   Allowlisted keys only.
   */
  public static function fromRecord(?array $record): array {
    if ($record === NULL) {
      return self::empty();
    }
    $commercial = CommercialAccountProjection::fromRecord($record);
    $tier = $record['tier'] ?? $record['client_tier'] ?? NULL;
    return [
      'companyName' => self::text(
        $record['company_name'] ?? $record['companyName'] ?? NULL,
      ),
      'tier' => is_string($tier) && in_array($tier, self::TIERS, TRUE)
        ? $tier
        : NULL,
      'accountManager' => self::text(
        $record['account_manager'] ?? $record['accountManager'] ?? NULL,
      ),
      'accountNumber' => $commercial['accountNumber'],
      'billingLegalName' => $commercial['billingLegalName'],
      'paymentMethodLabel' => $commercial['paymentMethodLabel'],
    ];
  }

  /**
   * Composes a portal clientProfile body from identity and profile facts.
   *
   * Status and account UUID stay identity-channel facts from the host.
   * Forbidden commercial keys are stripped even if the adapter supplies them.
   *
   * @param array<string, mixed> $subject
   *   Identity facts: status, optional account UUID.
   * @param array<string, mixed>|null $record
   *   Profile scalars, or NULL when absent.
   *
   * @return array<string, mixed>
   *   status + account + allowlisted profile keys.
   */
  public static function compose(array $subject, ?array $record): array {
    $status = $subject['status'] ?? '';
    if (!is_string($status) || $status === '') {
      throw new \InvalidArgumentException('invalid_status');
    }
    $account = $subject['account'] ?? NULL;
    if ($account !== NULL && (!is_string($account) || $account === '')) {
      throw new \InvalidArgumentException('invalid_account');
    }
    $ok = ($subject['ok'] ?? FALSE) === TRUE || $status === 'OK';
    $fields = $ok ? self::fromRecord($record) : self::empty();
    $body = [
      'status' => $status,
      'account' => $ok && is_string($account) ? $account : NULL,
    ] + $fields;
    foreach (self::FORBIDDEN as $forbidden) {
      unset($body[$forbidden]);
    }
    return $body;
  }

  /**
   * Reads one scalar, treating blank values as absent.
   */
  private static function text(mixed $value): ?string {
    return is_string($value) && trim($value) !== '' ? trim($value) : NULL;
  }

}
