<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Storage-free current buyer ownership for payment-read projections.
 *
 * Host GraphQL, OIDC, authmap, Profile reload, flood and audit stay on
 * the adapter. This policy never executes payments, never talks to a
 * payment engine and never caches an allow for later execution. Missing
 * infrastructure is unavailable, not deny.
 */
final class PaymentReadPolicy {

  /**
   * Current ownership holds for the verified subject and buyer reference.
   */
  public const ALLOW = 'allow';

  /**
   * Ownership fails. Same shape for missing and forged identifiers.
   */
  public const DENY = 'deny';

  /**
   * Adapter could not complete a current-state check.
   */
  public const UNAVAILABLE = 'unavailable';

  /**
   * Subject / account-number shape shared with the host evaluator.
   */
  private const TOKEN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D';

  /**
   * UUID shape for Profile references.
   */
  // phpcs:ignore Drupal.Files.LineLength.TooLong
  private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

  /**
   * Visitor roles that may hold payment-read ownership.
   *
   * @var list<string>
   */
  public const VISITOR_ROLES = ['client', 'partner'];

  /**
   * Evaluates ownership from host-supplied current-state facts.
   *
   * @param array<string, mixed> $facts
   *   Adapter facts. Extra keys are unread. Never pass query UID here.
   *
   * @return string
   *   allow, deny or unavailable.
   */
  public function evaluate(array $facts): string {
    return $this->check($facts, NULL);
  }

  /**
   * Binds a token-derived UID into the ownership evaluation.
   *
   * @param array<string, mixed> $facts
   *   Adapter facts including bound_uid from authenticated token context.
   *
   * @return string
   *   allow, deny or unavailable.
   */
  public function evaluateDelegated(array $facts): string {
    $bound = $facts['bound_uid'] ?? NULL;
    if (!is_int($bound) || $bound <= 1) {
      return self::DENY;
    }
    return $this->check($facts, $bound);
  }

  /**
   * Shared current-state evaluation.
   *
   * @param array<string, mixed> $facts
   *   Adapter facts.
   * @param int|null $bound_uid
   *   Token-bound UID, or NULL for the unbound internal path.
   */
  private function check(array $facts, ?int $bound_uid): string {
    $subject = $facts['subject'] ?? NULL;
    $profile_uuid = $facts['profile_uuid'] ?? $facts['profileUuid'] ?? NULL;
    $account_number = $facts['account_number'] ?? $facts['accountNumber'] ?? NULL;
    if (!is_string($subject) || preg_match(self::TOKEN, $subject) !== 1
      || !is_string($profile_uuid) || preg_match(self::UUID, $profile_uuid) !== 1
      || !is_string($account_number)
      || preg_match(self::TOKEN, $account_number) !== 1) {
      return self::DENY;
    }
    if (($facts['infrastructure_ok'] ?? TRUE) !== TRUE
      || ($facts['flood'] ?? FALSE) === TRUE) {
      return self::UNAVAILABLE;
    }
    $portal_uid = $facts['portal_uid'] ?? NULL;
    if (!is_int($portal_uid) || $portal_uid <= 1) {
      return self::DENY;
    }
    if ($bound_uid !== NULL && $portal_uid !== $bound_uid) {
      return self::DENY;
    }
    if (($facts['user_active'] ?? FALSE) !== TRUE
      || ($facts['user_has_client_role'] ?? FALSE) !== TRUE) {
      return self::DENY;
    }
    $roles = $facts['user_roles'] ?? [];
    if (!is_array($roles)) {
      return self::DENY;
    }
    foreach ($roles as $role_id) {
      if (!is_string($role_id)
        || !in_array($role_id, self::VISITOR_ROLES, TRUE)) {
        return self::DENY;
      }
    }
    if (($facts['coordinator_readable'] ?? TRUE) !== TRUE) {
      return self::DENY;
    }
    $profile_count = $facts['profile_count'] ?? NULL;
    if ($profile_count !== 1
      || ($facts['profile_uuid_match'] ?? FALSE) !== TRUE
      || ($facts['profile_published'] ?? FALSE) !== TRUE
      || ($facts['profile_owner_uid'] ?? NULL) !== $portal_uid) {
      return self::DENY;
    }
    $registry_count = $facts['registry_count'] ?? NULL;
    $registry_canonical = $facts['registry_canonical'] ?? NULL;
    $profile_canonical = $facts['profile_canonical'] ?? NULL;
    if ($registry_count !== 1
      || ($facts['registry_retired'] ?? FALSE) === TRUE
      || !is_string($registry_canonical) || $registry_canonical === ''
      || !is_string($profile_canonical) || $profile_canonical === ''
      || mb_strtoupper($registry_canonical) !== mb_strtoupper($profile_canonical)
      || mb_strtoupper($account_number) !== mb_strtoupper($profile_canonical)) {
      return self::DENY;
    }
    if (($facts['binding_still_matches'] ?? FALSE) !== TRUE) {
      return self::DENY;
    }
    if (($facts['audit'] ?? TRUE) !== TRUE) {
      return self::UNAVAILABLE;
    }
    return self::ALLOW;
  }

}
