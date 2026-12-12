<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Unit;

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
