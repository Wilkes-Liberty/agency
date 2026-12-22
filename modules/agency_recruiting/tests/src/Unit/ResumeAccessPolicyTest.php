<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Unit;

use Drupal\agency_recruiting\Access\PostingWindow;
use Drupal\agency_recruiting\Access\ResumeAccessPolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Claim-scoped résumé access; File Gate UUID only; no public URL or bytes.
 *
 * @group agency
 */
#[Group('agency')]
final class ResumeAccessPolicyTest extends TestCase {

  /**
   * Matching claim and File Gate UUID allow a host redemption path.
   */
  public function testClaimScopedAllow(): void {
    $policy = new ResumeAccessPolicy();
    $this->assertSame(
      ResumeAccessPolicy::ALLOW,
      $policy->evaluate($this->facts()),
    );
  }

  /**
   * Cross-applicant and mismatched bindings deny.
   */
  public function testCrossApplicantDenies(): void {
    $policy = new ResumeAccessPolicy();
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->evaluate($this->facts(['cross_applicant' => TRUE])),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->evaluate($this->facts(['claim_matches_application' => FALSE])),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->evaluate($this->facts(['resume_matches_application' => FALSE])),
    );
  }

  /**
   * Public URLs and inline bytes are never accepted.
   */
  public function testPublicUrlAndBytesDeny(): void {
    $policy = new ResumeAccessPolicy();
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->evaluate($this->facts(['public_url_present' => TRUE])),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->evaluate($this->facts(['inline_bytes' => TRUE])),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->acceptSubmit($this->submit([
        'inline_bytes' => TRUE,
      ])),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->acceptSubmit($this->submit([
        'data_uri' => TRUE,
      ])),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->acceptSubmit($this->submit([
        'remote_body' => TRUE,
      ])),
    );
  }

  /**
   * Quarantine and scan outages are unavailable, not allow.
   */
  public function testScanOutageIsUnavailable(): void {
    $policy = new ResumeAccessPolicy();
    $this->assertSame(
      ResumeAccessPolicy::UNAVAILABLE,
      $policy->evaluate($this->facts(['scan_ready' => FALSE])),
    );
    $this->assertSame(
      ResumeAccessPolicy::UNAVAILABLE,
      $policy->evaluate($this->facts(['quarantine_cleared' => FALSE])),
    );
    $this->assertSame(
      ResumeAccessPolicy::UNAVAILABLE,
      $policy->acceptSubmit($this->submit(['scan_accepted' => FALSE])),
    );
  }

  /**
   * Submit accepts a File Gate UUID only after scan acceptance.
   */
  public function testSubmitAcceptsFileGateUuidOnly(): void {
    $policy = new ResumeAccessPolicy();
    $this->assertSame(
      ResumeAccessPolicy::ALLOW,
      $policy->acceptSubmit($this->submit()),
    );
    $this->assertSame(
      ResumeAccessPolicy::DENY,
      $policy->acceptSubmit($this->submit([
        'resume_file_uuid' => 'not-a-uuid',
      ])),
    );
  }

  /**
   * A valid file cannot make an unverified role eligible.
   */
  public function testMissingPostingRefusesBoundSubmission(): void {
    $policy = new ResumeAccessPolicy();
    $facts = $this->submit(['posting_uuid' => '11111111-1111-4111-8111-111111111111']);
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts));
  }

  /**
   * An empty stored reference differs from a requested role with no result.
   */
  public function testGeneralApplicationAndFailedLookup(): void {
    $policy = new ResumeAccessPolicy();
    $uuid = '11111111-1111-4111-8111-111111111111';
    $posting = new PostingWindow($uuid, 7, 'published', 'open', 200);
    foreach (['posting_uuid', 'postingUuid'] as $key) {
      $empty = $this->submit([$key => '']);
      $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($empty));
      $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($empty, $posting, 199));
      $bound = $this->submit([$key => $uuid]);
      $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($bound, NULL, 199));
      $invalid = $this->submit([$key => ' ']);
      $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($invalid));
    }
    $conflict = $this->submit(['posting_uuid' => '', 'postingUuid' => $uuid]);
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($conflict));
  }

  /**
   * Closing early excludes only the matching role, even before its deadline.
   */
  public function testPostingClosureAndDeadline(): void {
    $policy = new ResumeAccessPolicy();
    $uuid = '11111111-1111-4111-8111-111111111111';
    $facts = $this->submit(['posting_uuid' => $uuid]);
    $posting = new PostingWindow($uuid, 7, 'published', 'open', 200);
    $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($facts, $posting, 199));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $posting, 200));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $posting, 201));
    $other = $this->submit(['posting_uuid' => '22222222-2222-4222-8222-222222222222']);
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($other, $posting, 199));
    $draft = new PostingWindow($uuid, 7, 'draft', 'open', 200);
    $this->assertNull($draft->close(7));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $posting));
    $conflict = $facts + ['postingUuid' => $other['posting_uuid']];
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($conflict, $posting, 199));
    $this->assertNull($posting->close(6));
    $closed = $posting->close(7);
    $this->assertNotNull($closed);
    $this->assertNull($closed->close(7));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $closed, 199));
    $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($this->submit()));
    foreach ([
      $draft,
      new PostingWindow($uuid, 7, 'published', 'paused', 200),
      new PostingWindow($uuid, 7, 'published', 'filled', 200),
      new PostingWindow($uuid, 7, 'published', 'open', NULL),
    ] as $ineligible) {
      $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $ineligible, 199));
    }
  }

  /**
   * An open-until-filled role accepts applications until it is closed.
   */
  public function testOpenUntilFilledPostingAcceptsUntilClosed(): void {
    $policy = new ResumeAccessPolicy();
    $uuid = '11111111-1111-4111-8111-111111111111';
    $facts = $this->submit(['posting_uuid' => $uuid]);
    $posting = new PostingWindow($uuid, 7, 'published', 'open', NULL, FALSE);
    $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($facts, $posting, 199));
    $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($facts, $posting, PHP_INT_MAX));
    // The server time is still required for a role-bound application.
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $posting));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $posting, 0));
    // A conflicting or mismatched reference is still refused.
    $other = '22222222-2222-4222-8222-222222222222';
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts + ['postingUuid' => $other], $posting, 199));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($this->submit(['posting_uuid' => $other]), $posting, 199));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($this->submit(['posting_uuid' => '']), $posting, 199));
    $closed = $posting->close(7);
    $this->assertNotNull($closed);
    $this->assertFalse($closed->deadlineRequired);
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $closed, 199));
    foreach ([
      new PostingWindow($uuid, 7, 'draft', 'open', NULL, FALSE),
      new PostingWindow($uuid, 7, 'published', 'paused', NULL, FALSE),
      new PostingWindow($uuid, 7, 'published', 'filled', NULL, FALSE),
      new PostingWindow($uuid, 0, 'published', 'open', NULL, FALSE),
    ] as $ineligible) {
      $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $ineligible, 199));
    }
  }

  /**
   * A deadline stays exclusive when the posting does not require one.
   */
  public function testOptionalDeadlineIsStillEnforced(): void {
    $policy = new ResumeAccessPolicy();
    $uuid = '11111111-1111-4111-8111-111111111111';
    $facts = $this->submit(['posting_uuid' => $uuid]);
    $posting = new PostingWindow($uuid, 7, 'published', 'open', 200, FALSE);
    $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($facts, $posting, 199));
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $posting, 200));
    // A zero deadline counts as missing, matching publication validation.
    $zero = new PostingWindow($uuid, 7, 'published', 'open', 0, FALSE);
    $this->assertSame(ResumeAccessPolicy::ALLOW, $policy->acceptSubmit($facts, $zero, 199));
    $required = new PostingWindow($uuid, 7, 'published', 'open', 0);
    $this->assertSame(ResumeAccessPolicy::DENY, $policy->acceptSubmit($facts, $required, 199));
  }

  /**
   * The default policy keeps requiring a deadline.
   */
  public function testDefaultPolicyRequiresDeadline(): void {
    $uuid = '11111111-1111-4111-8111-111111111111';
    $posting = new PostingWindow($uuid, 7, 'published', 'open', NULL);
    $this->assertTrue($posting->deadlineRequired);
    $this->assertFalse($posting->acceptsApplications(199));
    $this->assertTrue($posting->close(7)?->deadlineRequired);
  }

  /**
   * Career application stays recruiting, not intake or workforce.
   */
  public function testPolicyOmitsWorkforceAndIntakeAuthority(): void {
    $source = file_get_contents(
      dirname(__DIR__, 3) . '/src/Access/ResumeAccessPolicy.php',
    );
    $this->assertIsString($source);
    $this->assertStringNotContainsString('agency_intake', $source);
    $this->assertStringNotContainsString('inviteStaff', $source);
    $this->assertStringNotContainsString('agency_discovery', $source);
  }

  /**
   * Claim-scoped read facts.
   *
   * @param array<string, mixed> $overrides
   *   Differing fields.
   *
   * @return array<string, mixed>
   *   Adapter facts.
   */
  private function facts(array $overrides = []): array {
    return $overrides + [
      'claim_token_hash' => 'abc123',
      'resume_file_uuid' => '00000000-0000-4000-8000-0000000000dd',
      'application_uuid' => '11111111-1111-4111-8111-111111111111',
      'claim_matches_application' => TRUE,
      'resume_matches_application' => TRUE,
      'cross_applicant' => FALSE,
      'public_url_present' => FALSE,
      'inline_bytes' => FALSE,
      'scan_ready' => TRUE,
      'quarantine_cleared' => TRUE,
      'infrastructure_ok' => TRUE,
    ];
  }

  /**
   * Submit-path facts.
   *
   * @param array<string, mixed> $overrides
   *   Differing fields.
   *
   * @return array<string, mixed>
   *   Adapter facts.
   */
  private function submit(array $overrides = []): array {
    return $overrides + [
      'resume_file_uuid' => '00000000-0000-4000-8000-0000000000dd',
      'inline_bytes' => FALSE,
      'data_uri' => FALSE,
      'remote_body' => FALSE,
      'public_url_present' => FALSE,
      'scan_accepted' => TRUE,
      'infrastructure_ok' => TRUE,
    ];
  }

}
