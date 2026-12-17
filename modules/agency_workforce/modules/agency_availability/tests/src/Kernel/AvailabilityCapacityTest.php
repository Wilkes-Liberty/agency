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
   * Holds within capacity raise no conflict and report reserved hours.
   */
  public function testHoldsWithinCapacityRaiseNoConflict(): void {
    $offer = $this->offer('fit-offer-key');
    $this->hold('fit-first-key', $offer, ['quantity' => '12.5']);
    $this->hold('fit-second-key', $offer, [
      'engagement_uuid' => NULL,
      'opportunity_uuid' => '00000000-0000-4000-8000-00000000f002',
      'quantity' => '7.5',
    ]);
    $projection = $this->container->get('agency_availability.capacity')->offer($offer);
    $this->assertSame(2, $projection['active_holds']);
    $this->assertSame('20', $projection['reserved']);
    $quantities = array_column($projection['holds'], 'quantity');
    sort($quantities);
    $this->assertSame(['7.5', '12.5'], $quantities);
    $this->assertSame([], $projection['conflicts']);
  }

  /**
   * Holds that exceed capacity are surfaced, never released or resolved.
   *
   * Placement refuses an over-capacity hold, so only holds stored before
   * holds carried a quantity can exceed it. Each of those reserves the
   * whole offer.
   */
  public function testHoldsExceedingCapacityAreSurfacedNotResolved(): void {
    $offer = $this->offer('exceed-offer-key');
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_availability_hold');
    $ids = [];
    foreach (['00000000-0000-4000-8000-00000000e001', '00000000-0000-4000-8000-00000000e002'] as $engagement) {
      $hold = $storage->create([
        'availability_uuid' => $offer,
        'engagement_uuid' => $engagement,
        'reason' => 'Synthetic hold stored before quantities',
        'expires' => self::NOW + 86400 * 3,
        'coordinator_uid' => 2,
        'status' => 'placed',
      ]);
      $hold->save();
      $ids[] = $hold->uuid();
    }
    sort($ids);
    $this->asCoordinator();
    $projection = $this->container->get('agency_availability.capacity')->offer($offer);
    $this->assertSame('offered', $projection['state']);
    $this->assertSame(2, $projection['active_holds']);
    $this->assertSame('40', $projection['reserved']);
    $this->assertSame([['kind' => 'holds_exceed_capacity', 'hold_ids' => $ids]], $projection['conflicts']);
    foreach ($ids as $id) {
      $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $id));
    }
    foreach ($projection['holds'] as $hold) {
      $this->assertArrayNotHasKey('reason', $hold);
      $this->assertNull($hold['quantity']);
    }
    // A stored hold without a quantity leaves no capacity for a new one.
    $this->assertRefused('capacity_exceeded', fn () => $this->hold('exceed-new-key', $offer, ['quantity' => '1']));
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
