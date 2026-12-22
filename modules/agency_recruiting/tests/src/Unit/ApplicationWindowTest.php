<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Unit;

use Drupal\agency_recruiting\ApplicationWindow;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks site-local deadlines at the point of application.
 *
 * @group agency
 */
#[Group('agency')]
final class ApplicationWindowTest extends TestCase {

  /**
   * Both shortened and extended closing days include their final second.
   */
  public function testDaylightSavingBoundaries(): void {
    $zone = new \DateTimeZone('America/New_York');
    foreach ([
      '2026-03-08' => '2026-03-09T04:00:00Z',
      '2026-11-01' => '2026-11-02T05:00:00Z',
    ] as $date => $end) {
      $window = ApplicationWindow::fromLocalDate('posting', 2, 'published', 'open', $date, $zone, FALSE);
      $this->assertNotNull($window);
      $boundary = (new \DateTimeImmutable($end))->getTimestamp();
      $this->assertTrue($window->acceptsApplications($boundary - 1));
      $this->assertFalse($window->acceptsApplications($boundary));
    }
  }

  /**
   * Bad input cannot become an unlimited window or roll into another day.
   */
  public function testInvalidDates(): void {
    $zone = new \DateTimeZone('UTC');
    foreach (['2026-02-29', '2026-2-03', ' ', "2026-03-08\0", '2026-01-01T12:00', '1969-12-31'] as $date) {
      $this->assertNull(ApplicationWindow::fromLocalDate('posting', 2, 'published', 'open', $date, $zone, FALSE));
    }
  }

  /**
   * A missing deadline needs explicit permission and an eligible posting.
   */
  public function testMissingDate(): void {
    $zone = new \DateTimeZone('UTC');
    foreach ([NULL, ''] as $date) {
      $window = ApplicationWindow::fromLocalDate('posting', 2, 'published', 'open', $date, $zone);
      $this->assertNotNull($window);
      $this->assertFalse($window->acceptsApplications(1700000000));
      foreach ([
        ['published', 'open', TRUE],
        ['draft', 'open', FALSE],
        ['published', 'paused', FALSE],
      ] as [$status, $hiring, $expected]) {
        $window = ApplicationWindow::fromLocalDate('posting', 2, $status, $hiring, $date, $zone, FALSE);
        $this->assertNotNull($window);
        $this->assertSame($expected, $window->acceptsApplications(1700000000));
      }
    }
  }

}
