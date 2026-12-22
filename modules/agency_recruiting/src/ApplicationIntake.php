<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting;

use Drupal\agency_recruiting\Access\PostingWindow;
use Drupal\agency_recruiting\Access\ResumeAccessPolicy;

/**
 * Checks a file-backed application against the reviewed posting revision.
 *
 * Both form and API adapters must authenticate the applicant's file claim
 * and resolve the current posting under the submission lock. This check
 * neither consumes the claim nor writes a submission.
 */
final readonly class ApplicationIntake {

  public function __construct(private ResumeAccessPolicy $resumes) {}

  /**
   * Checks the requested role separately from trusted file evidence.
   *
   * @param array<string, mixed> $file
   *   Trusted File Gate facts only. Claim verification must cover this file,
   *   applicant and application scope. Never populate this from form input.
   * @param string|null $requestedUuid
   *   Explicit posting reference, or NULL for a general application.
   * @param int|null $reviewedRevision
   *   Revision presented to the applicant.
   * @param \Drupal\agency_recruiting\Access\PostingWindow|null $current
   *   Current locked posting, if resolved.
   * @param int $now
   *   Server time in seconds.
   * @param bool $allowGeneral
   *   Whether the trusted site policy accepts a general application.
   *
   * @return string
   *   One of the ResumeAccessPolicy decisions.
   */
  public function check(
    array $file,
    ?string $requestedUuid,
    ?int $reviewedRevision,
    ?PostingWindow $current,
    int $now,
    bool $allowGeneral = FALSE,
  ): string {
    if ($now < 1 || ($file['claim_verified'] ?? FALSE) !== TRUE
      || array_key_exists('postingUuid', $file)
      || array_key_exists('posting_uuid', $file)
      || array_key_exists('resumeFileUuid', $file)) {
      return ResumeAccessPolicy::DENY;
    }
    if ($requestedUuid === NULL) {
      if (!$allowGeneral || $reviewedRevision !== NULL || $current !== NULL) {
        return ResumeAccessPolicy::DENY;
      }
    }
    elseif ($requestedUuid === '' || $current === NULL || $reviewedRevision !== $current->revision) {
      return ResumeAccessPolicy::DENY;
    }
    $file['posting_uuid'] = $requestedUuid;
    $decision = $this->resumes->acceptSubmit($file, $current, $now);
    if ($decision === ResumeAccessPolicy::ALLOW && ($file['quarantine_cleared'] ?? FALSE) !== TRUE) {
      return ResumeAccessPolicy::UNAVAILABLE;
    }
    return $decision;
  }

}
