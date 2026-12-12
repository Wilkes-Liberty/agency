<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\ClientProfileProjection;
use Drupal\agency_engagement\CommercialAccountProjection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Client-profile feed composition; never merges personProfile or pay rails.
 *
 * @group agency
 */
#[Group('agency')]
final class AgencyClientProfileProjectionTest extends TestCase {

  /**
   * Empty projection is exactly the ratified allowlist.
   */
  public function testEmptyProjectionIsExactlyTheAllowlist(): void {
    $empty = ClientProfileProjection::empty();
    $this->assertSame(ClientProfileProjection::KEYS, array_keys($empty));
    foreach (ClientProfileProjection::KEYS as $key) {
      $this->assertNull($empty[$key]);
    }
  }

  /**
   * Forbidden feed keys stay off the allowlist and empty body.
   */
  public function testForbiddenKeysAreAbsent(): void {
    foreach (ClientProfileProjection::FORBIDDEN as $key) {
      $this->assertNotContains($key, ClientProfileProjection::KEYS);
      $this->assertArrayNotHasKey($key, ClientProfileProjection::empty());
    }
  }

  /**
   * Missing record is empty; commercial keys stay nested in the allowlist.
   */
  public function testMissingRecordIsEmpty(): void {
    $this->assertSame(
      ClientProfileProjection::empty(),
      ClientProfileProjection::fromRecord(NULL),
    );
    $this->assertSame(
      CommercialAccountProjection::KEYS,
      array_values(array_intersect(
        ClientProfileProjection::KEYS,
        CommercialAccountProjection::KEYS,
      )),
    );
  }

  /**
   * Unknown tiers and payment methods do not pass through.
   */
  public function testUnknownTierAndPaymentMethodsAreNull(): void {
    $projection = ClientProfileProjection::fromRecord([
      'company_name' => 'Acme',
      'tier' => 'gold',
      'account_manager' => 'Pat',
      'account_number' => 'ACCT-1',
      'billing_legal_name' => 'Acme LLC',
      'payment_method' => 'cash',
      'payment_labels' => ['cash' => 'Cash', 'invoice' => 'Invoice'],
    ]);
    $this->assertSame('Acme', $projection['companyName']);
    $this->assertNull($projection['tier']);
    $this->assertSame('Pat', $projection['accountManager']);
    $this->assertSame('ACCT-1', $projection['accountNumber']);
    $this->assertSame('Acme LLC', $projection['billingLegalName']);
    $this->assertNull($projection['paymentMethodLabel']);
  }

  /**
   * Allowlisted record maps to the feed shape.
   */
  public function testAllowlistedRecordMaps(): void {
    $projection = ClientProfileProjection::fromRecord([
      'companyName' => 'Acme',
      'tier' => 'b',
      'accountManager' => 'Pat',
      'accountNumber' => 'ACCT-1',
      'billingLegalName' => 'Acme LLC',
      'payment_method' => 'invoice',
      'payment_labels' => ['invoice' => 'Invoice'],
      'taxId' => 'should-not-pass',
      'opportunity' => ['id' => 1],
      'payUrl' => 'https://example.test/pay',
    ]);
    $this->assertSame(ClientProfileProjection::KEYS, array_keys($projection));
    $this->assertSame('Acme', $projection['companyName']);
    $this->assertSame('b', $projection['tier']);
    $this->assertSame('Pat', $projection['accountManager']);
    $this->assertSame('Invoice', $projection['paymentMethodLabel']);
    foreach (ClientProfileProjection::FORBIDDEN as $key) {
      $this->assertArrayNotHasKey($key, $projection);
    }
  }

  /**
   * Compose keeps identity status/account and strips forbidden adapter keys.
   */
  public function testComposeKeepsIdentityAndStripsForbidden(): void {
    $body = ClientProfileProjection::compose(
      [
        'status' => 'OK',
        'ok' => TRUE,
        'account' => 'user-uuid',
        'opportunity' => 'smuggle',
      ],
      [
        'company_name' => 'Acme',
        'tier' => 'a',
        'invitation' => 'token',
        'payUrl' => 'https://example.test/pay',
      ],
    );
    $this->assertSame('OK', $body['status']);
    $this->assertSame('user-uuid', $body['account']);
    $this->assertSame('Acme', $body['companyName']);
    $this->assertSame('a', $body['tier']);
    foreach (ClientProfileProjection::FORBIDDEN as $key) {
      $this->assertArrayNotHasKey($key, $body);
    }
  }

  /**
   * Non-OK identity clears profile fields and account.
   */
  public function testNonOkIdentityClearsFields(): void {
    $body = ClientProfileProjection::compose(
      [
        'status' => 'NOT_LINKED',
        'ok' => FALSE,
        'account' => 'user-uuid',
      ],
      ['company_name' => 'Acme', 'tier' => 'a'],
    );
    $this->assertSame('NOT_LINKED', $body['status']);
    $this->assertNull($body['account']);
    $this->assertNull($body['companyName']);
    $this->assertNull($body['tier']);
  }

  /**
   * Person-profile and payment-engine identifiers stay out of source.
   */
  public function testProjectionOmitsPersonProfileAndPaymentEngine(): void {
    $source = file_get_contents(
      dirname(__DIR__, 3) . '/src/ClientProfileProjection.php',
    );
    $this->assertIsString($source);
    $this->assertDoesNotMatchRegularExpression('/personProfile/', $source);
    $this->assertStringNotContainsString('agency_commercial\\Payment\\', $source);
    $this->assertStringNotContainsString('MonetaResponse', $source);
  }

  /**
   * Invalid identity status is refused.
   */
  public function testInvalidStatusIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('invalid_status');
    ClientProfileProjection::compose(['status' => ''], NULL);
  }

}
