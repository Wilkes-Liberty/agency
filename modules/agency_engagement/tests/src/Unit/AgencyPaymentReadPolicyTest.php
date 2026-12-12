<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\PaymentCollectionPolicy;
use Drupal\agency_engagement\PaymentReadPolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Payment-read ownership stays storage-free and never executes payments.
 *
 * @group agency
 */
#[Group('agency')]
final class AgencyPaymentReadPolicyTest extends TestCase {

  /**
   * Verified current buyer facts allow a payment-read projection.
   */
  public function testOwnerAllows(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::ALLOW,
      $policy->evaluate($this->facts()),
    );
  }

  /**
   * Forged subject, Profile UUID or account number deny before ownership.
   */
  public function testForgedReferencesDeny(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['subject' => 'buyer a'])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['profile_uuid' => 'invalid'])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['account_number' => 'OTHER-1'])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['subject' => ''])),
    );
  }

  /**
   * Missing, root or reassigned portal bindings deny.
   */
  public function testBindingFailuresDeny(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['portal_uid' => 0])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['portal_uid' => 1])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['binding_still_matches' => FALSE])),
    );
  }

  /**
   * Blocked, staff and non-client accounts never inherit buyer access.
   */
  public function testPrivilegedAndInactiveDeny(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['user_active' => FALSE])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['user_has_client_role' => FALSE])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['user_roles' => ['client', 'staff']])),
    );
  }

  /**
   * Ambiguous, unpublished or reassigned profiles deny.
   */
  public function testProfileFailuresDeny(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['profile_count' => 2])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['profile_published' => FALSE])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['profile_owner_uid' => 99])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['profile_uuid_match' => FALSE])),
    );
  }

  /**
   * Retired, mismatched and missing registry rows deny after earlier success.
   */
  public function testRegistryFailuresDeny(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['registry_retired' => TRUE])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts([
        'registry_canonical' => 'OTHER-00000001',
      ])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluate($this->facts(['registry_count' => 0])),
    );
  }

  /**
   * Infrastructure and flood failures are unavailable, not deny.
   */
  public function testInfrastructureIsUnavailable(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::UNAVAILABLE,
      $policy->evaluate($this->facts(['infrastructure_ok' => FALSE])),
    );
    $this->assertSame(
      PaymentReadPolicy::UNAVAILABLE,
      $policy->evaluate($this->facts(['flood' => TRUE])),
    );
    $this->assertSame(
      PaymentReadPolicy::UNAVAILABLE,
      $policy->evaluate($this->facts(['audit' => FALSE])),
    );
  }

  /**
   * Delegated evaluation requires a non-root token UID matching the portal map.
   */
  public function testDelegatedRequiresBoundUid(): void {
    $policy = new PaymentReadPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluateDelegated($this->facts(['bound_uid' => 0])),
    );
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluateDelegated($this->facts([
        'bound_uid' => 12,
        'portal_uid' => 5,
      ])),
    );
    $this->assertSame(
      PaymentReadPolicy::ALLOW,
      $policy->evaluateDelegated($this->facts([
        'bound_uid' => 5,
        'portal_uid' => 5,
      ])),
    );
  }

  /**
   * Collection reuses ownership and never invents Moneta or charge authority.
   */
  public function testCollectionOwnershipWinsAndBillingIsExplicit(): void {
    $policy = new PaymentCollectionPolicy();
    $this->assertSame(
      PaymentReadPolicy::DENY,
      $policy->evaluateDelegated($this->facts([
        'bound_uid' => 5,
        'user_active' => FALSE,
        'billing_collection' => PaymentReadPolicy::ALLOW,
      ])),
    );
    $this->assertSame(
      PaymentReadPolicy::UNAVAILABLE,
      $policy->evaluateDelegated($this->facts([
        'bound_uid' => 5,
      ])),
    );
    $this->assertSame(
      PaymentReadPolicy::ALLOW,
      $policy->evaluateDelegated($this->facts([
        'bound_uid' => 5,
        'billing_collection' => PaymentReadPolicy::ALLOW,
      ])),
    );
    $source = file_get_contents(
      dirname(__DIR__, 3) . '/src/PaymentCollectionPolicy.php',
    );
    $this->assertIsString($source);
    $this->assertStringNotContainsString(
      'agency_commercial\\Payment\\',
      $source,
    );
    $this->assertStringNotContainsString('PaymentIntent', $source);
    $this->assertStringNotContainsString('Stripe', $source);
  }

  /**
   * Payment-read policy source stays engine-neutral.
   */
  public function testReadPolicyOmitsPaymentExecution(): void {
    $source = file_get_contents(
      dirname(__DIR__, 3) . '/src/PaymentReadPolicy.php',
    );
    $this->assertIsString($source);
    $this->assertStringNotContainsString(
      'agency_commercial\\Payment\\',
      $source,
    );
    $this->assertStringNotContainsString('PaymentIntent', $source);
    $this->assertDoesNotMatchRegularExpression(
      '/\\bcharge\\b/i',
      $source,
    );
  }

  /**
   * Current buyer ownership facts.
   *
   * @param array<string, mixed> $overrides
   *   Fields that differ from a successful ownership check.
   *
   * @return array<string, mixed>
   *   Adapter facts.
   */
  private function facts(array $overrides = []): array {
    return $overrides + [
      'subject' => 'buyer-a',
      'profile_uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
      'account_number' => 'ACCT-00000001',
      'portal_uid' => 5,
      'user_active' => TRUE,
      'user_has_client_role' => TRUE,
      'user_roles' => ['client'],
      'coordinator_readable' => TRUE,
      'profile_count' => 1,
      'profile_uuid_match' => TRUE,
      'profile_published' => TRUE,
      'profile_owner_uid' => 5,
      'registry_count' => 1,
      'registry_retired' => FALSE,
      'registry_canonical' => 'ACCT-00000001',
      'profile_canonical' => 'ACCT-00000001',
      'binding_still_matches' => TRUE,
      'infrastructure_ok' => TRUE,
      'flood' => FALSE,
      'audit' => TRUE,
    ];
  }

}
