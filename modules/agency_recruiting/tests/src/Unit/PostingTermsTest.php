<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Unit;

use Drupal\agency_recruiting\PostingTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks optional candidate pay terms and exact range boundaries.
 */
#[Group('agency')]
final class PostingTermsTest extends TestCase {

  /**
   * Incomplete or invalid terms cannot become a compensation offer.
   */
  #[DataProvider('invalidTerms')]
  public function testInvalidTerms(?string $id, ?string $min, ?string $max, ?string $currency, ?string $period): void {
    $this->expectException(\InvalidArgumentException::class);
    new PostingTerms($id, $min, $max, $currency, $period);
  }

  /**
   * Provides malformed identifiers, partial terms and invalid ranges.
   */
  public static function invalidTerms(): iterable {
    foreach (['', ' ', "A\n", 'É', str_repeat('R', 65)] as $id) {
      yield [$id, NULL, NULL, NULL, NULL];
    }
    yield [NULL, NULL, '1', 'USD', 'HOUR'];
    yield [NULL, '0', NULL, 'USD', 'HOUR'];
    yield [NULL, '0', '1', NULL, 'HOUR'];
    yield [NULL, '0', '1', 'USD', NULL];
    yield [NULL, NULL, NULL, 'USD', NULL];
    yield [NULL, '9999999999.99', '9999999999.98', 'EUR', 'YEAR'];
    yield [NULL, '0', '10000000000', 'EUR', 'YEAR'];
    yield [NULL, '0', '1', 'US1', 'DAY'];
    yield [NULL, '0', '1', 'USD', 'QUARTER'];
    foreach (['', '-1', '1.005', '1e2', '1,000', ' 1', "1\n"] as $amount) {
      yield [NULL, $amount, '2000', 'USD', 'MONTH'];
    }
  }

  /**
   * A requisition can exist independently of compensation.
   */
  public function testAbsentCompensation(): void {
    $id = str_repeat('R', 64);
    $terms = new PostingTerms($id);
    $this->assertSame($id, $terms->requisitionId);
    $this->assertFalse($terms->hasCompensation());
    $this->assertNull($terms->currency);
    $this->assertNull((new PostingTerms())->requisitionId);
  }

  /**
   * Zero, equal amounts and the largest hundredth survive without rounding.
   */
  public function testExactRange(): void {
    foreach (['HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR'] as $period) {
      $terms = new PostingTerms(NULL, '0', '9999999999.99', 'CAD', $period);
      $this->assertTrue($terms->hasCompensation());
      $this->assertSame('0.00', $terms->minimum);
      $this->assertSame('9999999999.99', $terms->maximum);
      $this->assertSame('CAD', $terms->currency);
      $this->assertSame($period, $terms->period);
    }
    $flat = new PostingTerms('REQ-01', '9.5', '9.50', 'USD', 'HOUR');
    $this->assertSame('9.50', $flat->minimum);
    $this->assertSame($flat->minimum, $flat->maximum);
    $this->assertSame('10.00', (new PostingTerms(NULL, '9.99', '10', 'USD', 'HOUR'))->maximum);
  }

}
