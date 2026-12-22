<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting\Access;

/**
 * Storage-free claim-scoped résumé access for recruiting applications.
 *
 * Résumé bytes stay in File Gate. Agency stores only the File Gate UUID.
 * Host upload tokens, quarantine and scan jobs stay on File Gate. This
 * policy never mints a principal, workforce classification or staff
 * invitation, and never invents a public or derivative URL.
 */
final class ResumeAccessPolicy {

  /**
   * Claim holder may redeem the File Gate reference once under host rules.
   */
  public const ALLOW = 'allow';

  /**
   * Claim, application or File Gate binding fails.
   */
  public const DENY = 'deny';

  /**
   * Scan, quarantine or infrastructure is not ready.
   */
  public const UNAVAILABLE = 'unavailable';

  /**
   * UUID shape for File Gate and application references.
   */
  // phpcs:ignore Drupal.Files.LineLength.TooLong
  private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

  /**
   * Decides whether a claim may access one application résumé reference.
   *
   * @param array<string, mixed> $facts
   *   Host adapter facts. Extra keys are unread.
   *
   * @return string
   *   allow, deny or unavailable.
   */
  public function evaluate(array $facts): string {
    $claim = $facts['claim_token_hash'] ?? NULL;
    $resume = $facts['resume_file_uuid'] ?? $facts['resumeFileUuid'] ?? NULL;
    $application = $facts['application_uuid'] ?? $facts['applicationUuid'] ?? NULL;
    if (!is_string($claim) || $claim === ''
      || !is_string($resume) || preg_match(self::UUID, $resume) !== 1
      || !is_string($application)
      || preg_match(self::UUID, $application) !== 1) {
      return self::DENY;
    }
    if (($facts['claim_matches_application'] ?? FALSE) !== TRUE
      || ($facts['resume_matches_application'] ?? FALSE) !== TRUE
      || ($facts['cross_applicant'] ?? FALSE) === TRUE
      || ($facts['public_url_present'] ?? FALSE) === TRUE
      || ($facts['inline_bytes'] ?? FALSE) === TRUE) {
      return self::DENY;
    }
    if (($facts['scan_ready'] ?? FALSE) !== TRUE
      || ($facts['quarantine_cleared'] ?? FALSE) !== TRUE
      || ($facts['infrastructure_ok'] ?? TRUE) !== TRUE) {
      return self::UNAVAILABLE;
    }
    return self::ALLOW;
  }

  /**
   * Submit-path check: File Gate UUID only, no bytes or remote bodies.
   *
   * @param array<string, mixed> $facts
   *   Trusted adapter facts, never request data. Preserve the requested
   *   posting UUID even when lookup fails. Only a verified general application
   *   may supply an empty reference.
   * @param \Drupal\agency_recruiting\Access\PostingWindow|null $posting
   *   Current posting from trusted storage, absent for general applications.
   * @param int|null $now
   *   Current server time for role-bound applications.
   *
   * @return string
   *   allow, deny or unavailable.
   */
  public function acceptSubmit(array $facts, ?PostingWindow $posting = NULL, ?int $now = NULL): string {
    $uuid = $facts['posting_uuid'] ?? $facts['postingUuid'] ?? NULL;
    if (isset($facts['postingUuid']) && $facts['postingUuid'] !== $uuid) {
      return self::DENY;
    }
    // Drupal's absent posting field casts to an empty string.
    if (($uuid !== NULL && $uuid !== '') || $posting !== NULL) {
      if (!is_string($uuid) || preg_match(self::UUID, $uuid) !== 1
        || $posting === NULL || $posting->uuid !== $uuid
        || $now === NULL || !$posting->acceptsApplications($now)) {
        return self::DENY;
      }
    }
    $resume = $facts['resume_file_uuid'] ?? $facts['resumeFileUuid'] ?? NULL;
    if (($facts['inline_bytes'] ?? FALSE) === TRUE
      || ($facts['data_uri'] ?? FALSE) === TRUE
      || ($facts['remote_body'] ?? FALSE) === TRUE
      || ($facts['public_url_present'] ?? FALSE) === TRUE) {
      return self::DENY;
    }
    if (!is_string($resume) || preg_match(self::UUID, $resume) !== 1) {
      return self::DENY;
    }
    if (($facts['scan_accepted'] ?? FALSE) !== TRUE
      || ($facts['infrastructure_ok'] ?? TRUE) !== TRUE) {
      return self::UNAVAILABLE;
    }
    return self::ALLOW;
  }

}
