<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Capacity read: computed freshness and expiry, surfaced conflicts.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityCapacityTest extends AvailabilityKernelTestBase {

  /**
   * Two placed holds on one offer surface as a conflict; neither is released.
   */
  public function testCompetingHoldsAreSurfacedNotResolved(): void {
    $offer = $this->offer('compete-offer-key');
    $first = $this->hold('compete-first-key', $offer);
    $second = $this->hold('compete-second-key', $offer, [
      'engagement_uuid' => NULL,
      'opportunity_uuid' => '00000000-0000-4000-8000-00000000f002',
    ]);
    $projection = $this->container->get('agency_availability.capacity')->offer($offer);
    $this->assertSame('offered', $projection['state']);
    $this->assertSame(2, $projection['active_holds']);
    $ids = [$first, $second];
    sort($ids);
    $this->assertSame([['kind' => 'competing_holds', 'hold_ids' => $ids]], $projection['conflicts']);
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $first));
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $second));
    foreach ($projection['holds'] as $hold) {
      $this->assertArrayNotHasKey('reason', $hold);
    }
  }

  /**
   * Stale offers read as unknown, ended windows as expired; nothing stored.
   */
  public function testFreshnessAndExpiryAreComputed(): void {
    $offer = $this->offer('fresh-offer-key');
    $hold = $this->hold('fresh-hold-key', $offer, ['expires' => self::NOW + 86400 * 10]);
    $capacity = $this->container->get('agency_availability.capacity');

    $this->clock->now = self::NOW + 86400 * 2;
    $stale = $capacity->offer($offer);
    $this->assertSame('unknown', $stale['state']);
    $this->assertSame([['kind' => 'offer_unknown', 'hold_ids' => [$hold]]], $stale['conflicts']);

    $this->clock->now = self::NOW + 86400 * 8;
    $ended = $capacity->offer($offer);
    $this->assertSame('expired', $ended['state']);

    $this->clock->now = self::NOW + 86400 * 10;
    $lapsed = $capacity->offer($offer);
    $this->assertSame('expired', $lapsed['holds'][0]['state']);
    $this->assertSame(0, $lapsed['active_holds']);
    $this->assertSame([], $lapsed['conflicts']);

    $this->assertSame('offered', $this->storedStatus('agency_availability', $offer));
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $hold));
  }

  /**
   * Person reads list that person's offers only, in window order.
   */
  public function testPersonReadListsOwnOffersInOrder(): void {
    $later = $this->offer('order-later-key', [
      'window_start' => self::NOW + 86400 * 3,
    ]);
    $earlier = $this->offer('order-earlier-key');
    $this->asCoordinator();
    $list = $this->container->get('agency_availability.capacity')->person($this->person);
    $this->assertSame([$earlier, $later], array_column($list, 'availability_id'));
    $this->assertSame([], $this->container->get('agency_availability.capacity')
      ->person('00000000-0000-4000-8000-0000000000aa'));
  }

  /**
   * The read is coordinator-only and fails closed.
   */
  public function testCapacityReadRequiresCoordinator(): void {
    $offer = $this->offer('read-offer-key');
    $this->asParticipant();
    $capacity = $this->container->get('agency_availability.capacity');
    $this->assertRefused('forbidden', fn () => $capacity->offer($offer));
    $this->assertRefused('forbidden', fn () => $capacity->person($this->person));
    $this->asCoordinator();
    $this->assertRefused('not_found', fn () => $capacity
      ->offer('00000000-0000-4000-8000-0000000000ab'));
  }

}
