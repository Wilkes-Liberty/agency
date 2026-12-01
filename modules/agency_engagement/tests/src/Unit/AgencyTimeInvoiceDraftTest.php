<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\TimeInvoiceDraft;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Invoice boundary failures: exact money, claims and private-data exclusion.
 *
 * @group agency
 */
#[Group('agency')]
final class AgencyTimeInvoiceDraftTest extends TestCase {

  /**
   * Seconds and independently rounded lines survive an invoice snapshot.
   */
  public function testExactSecondsAndLineRounding(): void {
    $body = $this->draft([
      $this->line(2, 3601),
      $this->line(1, 1800),
    ], [1 => NULL, 2 => NULL]);
    $this->assertSame(15003, $body['total_minor']);
    $this->assertSame([1, 2], array_column($body['groups'][0]['lines'], 'id'));
    $half = $this->draft([
      $this->line(1, 1800),
      $this->line(2, 1800),
    ], [1 => NULL, 2 => NULL], terms: ['hourly_rate_minor' => 1]);
    $this->assertSame(2, $half['total_minor']);
    $this->assertSame('draft', $half['state']);
    $this->assertArrayNotHasKey('payment', $half);
  }

  /**
   * Revisions retain all claims, including work corrected to nonbillable.
   */
  public function testRevisionCannotDropOrAcquireClaims(): void {
    $lines = [$this->line(1), $this->line(2)];
    $lines[1]['billable'] = FALSE;
    $revised = $this->draft($lines, [1 => 9, 2 => 9], 9, [2, 1]);
    $this->assertSame(10000, $revised['total_minor']);
    $this->assertSame(0, $revised['groups'][0]['lines'][1]['amount_minor']);
    $this->refused(fn() => $this->draft($lines, [1 => 9, 2 => 10], 9, [1, 2]));
    $this->refused(fn() => $this->draft([$lines[0]], [1 => 9], 9, [1, 2]));
    $this->refused(fn() => $this->draft($lines, [1 => 9, 2 => NULL], 9, [1, 2]));
    $this->refused(fn() => $this->draft($lines, [1 => NULL, 2 => NULL]));
    $this->refused(fn() => $this->draft([$lines[0]], [1 => 9]));
  }

  /**
   * Malformed and private entry data cannot become merchant-visible lines.
   */
  public function testMalformedLinesAreRefused(): void {
    foreach ([
      ['seconds' => '3600'],
      ['seconds' => 0],
      ['seconds' => 604801],
      ['public_summary' => ' '],
      ['note' => 'Private contributor note'],
      ['billable' => 1],
      ['revision' => 0],
    ] as $change) {
      $this->refused(fn() => $this->draft([
        array_replace($this->line(1), $change),
      ], [1 => NULL]));
    }
    $this->refused(fn() => $this->draft([], []));
    $this->refused(fn() => $this->draft([$this->line(1), $this->line(1)], [1 => NULL]));
    $this->refused(fn() => $this->draft([$this->line(1)], []));
  }

  /**
   * Terms cannot coerce money or admit provider credentials and extra fields.
   */
  public function testMalformedTermsAreRefused(): void {
    foreach ([
      ['hourly_rate_minor' => '10000'],
      ['hourly_rate_minor' => 100000001],
      ['currency' => 'usd'],
      ['minor_digits' => 1],
      ['merchant' => ' '],
      ['timezone' => 'not-a-zone'],
      ['locale' => NULL],
      ['payment_token' => 'opaque'],
    ] as $change) {
      $this->refused(fn() => $this->draft([$this->line(1)], [1 => NULL], terms: $change));
    }
  }

  /**
   * Calls the pure planner using synthetic approved host projections.
   */
  private function draft(array $lines, array $claims, ?int $supersedes = NULL, ?array $previous = NULL, array $terms = []): array {
    return TimeInvoiceDraft::snapshot(4, 'Delivery', 'Client', $lines, $claims, array_replace([
      'merchant' => 'Synthetic merchant',
      'currency' => 'USD',
      'minor_digits' => 2,
      'hourly_rate_minor' => 10000,
      'rate_reference' => 'Agreement v1',
      'locale' => 'en',
      'timezone' => 'UTC',
    ], $terms), $supersedes, $previous);
  }

  /**
   * Provides only the public fields approved by the host projection.
   */
  private function line(int $id, int $seconds = 3600): array {
    return [
      'id' => $id,
      'revision' => 1,
      'person' => 'Contributor',
      'task' => 'Delivery',
      'date' => '2026-09-30',
      'public_summary' => 'Completed work',
      'seconds' => $seconds,
      'billable' => TRUE,
    ];
  }

  /**
   * Checks the exception without catching this test's own failure.
   */
  private function refused(\Closure $operation): void {
    try {
      $operation();
    }
    catch (\InvalidArgumentException | \DomainException $error) {
      $this->assertNotSame('', $error->getMessage());
      return;
    }
    $this->fail('Invalid invoice input was accepted.');
  }

}
