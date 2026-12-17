<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency_availability\Entity\Availability;
use Drupal\agency_availability\Entity\AvailabilityHold;
use Drupal\agency_availability\Exception\AvailabilityRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Coordinator read of offered capacity, holds and surfaced conflicts.
 *
 * Capacity and hold quantities are hours. A placed, unexpired hold
 * reserves its quantity; reserved is their sum.
 *
 * Freshness, expiry and conflicts are computed at read time and never
 * stored. Nothing here releases, resolves or reorders holds. Hold reasons
 * are confidential and are not projected.
 */
final class AvailabilityCapacity {

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly CoordinatorAccess $coordinators,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Projects one offer.
   *
   * @return array<string, mixed>
   *   The capacity projection.
   */
  public function offer(string $uuid): array {
    $this->coordinators->coordinator();
    if (!Uuid::isValid($uuid)) {
      throw new AvailabilityRefusal('invalid');
    }
    $offers = $this->load('agency_availability', ['uuid' => strtolower($uuid)]);
    $offer = $offers ? reset($offers) : NULL;
    if (!$offer instanceof Availability) {
      throw new AvailabilityRefusal('not_found');
    }
    return $this->project($offer, $this->time->getCurrentTime());
  }

  /**
   * Projects every offer for one person, ordered by window start.
   *
   * @return list<array<string, mixed>>
   *   Capacity projections.
   */
  public function person(string $personUuid): array {
    $this->coordinators->coordinator();
    if (!Uuid::isValid($personUuid)) {
      throw new AvailabilityRefusal('invalid');
    }
    $now = $this->time->getCurrentTime();
    $projections = [];
    foreach ($this->load('agency_availability', ['person_uuid' => strtolower($personUuid)]) as $offer) {
      if ($offer instanceof Availability) {
        $projections[] = $this->project($offer, $now);
      }
    }
    usort($projections, static fn (array $a, array $b): int => [
      $a['window_start'],
      $a['availability_id'],
    ] <=> [$b['window_start'], $b['availability_id']]);
    return $projections;
  }

  /**
   * Builds the allowlisted projection for one offer.
   *
   * @return array<string, mixed>
   *   Offer, holds and conflicts.
   */
  private function project(Availability $offer, int $now): array {
    $state = $offer->readState($now);
    $capacity = $offer->scalar('capacity');
    $holds = [];
    $active = [];
    $reserved = [];
    foreach ($this->load('agency_availability_hold', ['availability_uuid' => $offer->uuid()]) as $hold) {
      if (!$hold instanceof AvailabilityHold) {
        continue;
      }
      $hold_state = $hold->readState($now);
      $holds[] = [
        'hold_id' => $hold->uuid(),
        'state' => $hold_state,
        'offer_state' => $state,
        'engagement_id' => $hold->scalar('engagement_uuid') ?: NULL,
        'opportunity_id' => $hold->scalar('opportunity_uuid') ?: NULL,
        'quantity' => $hold->scalar('quantity') === ''
          ? NULL
          : Hours::format(Hours::sum([$hold->scalar('quantity')])),
        'expires' => (int) $hold->scalar('expires'),
      ];
      if ($hold_state === 'placed') {
        $active[] = $hold->uuid();
        $reserved[] = $hold->reservedHours($capacity);
      }
    }
    usort($holds, static fn (array $a, array $b): int => [
      $a['expires'],
      $a['hold_id'],
    ] <=> [$b['expires'], $b['hold_id']]);
    sort($active);
    $conflicts = [];
    $total = Hours::sum($reserved);
    if (Hours::exceeds($total, $capacity)) {
      $conflicts[] = ['kind' => 'holds_exceed_capacity', 'hold_ids' => $active];
    }
    if ($active && $state !== 'offered') {
      $conflicts[] = ['kind' => 'offer_' . $state, 'hold_ids' => $active];
    }
    return [
      'availability_id' => $offer->uuid(),
      'person_id' => $offer->scalar('person_uuid'),
      'state' => $state,
      'window_start' => (int) $offer->scalar('window_start'),
      'window_end' => (int) $offer->scalar('window_end'),
      'timezone' => $offer->scalar('timezone'),
      'capacity' => $offer->scalar('capacity'),
      'fresh_until' => (int) $offer->scalar('fresh_until'),
      'active_holds' => count($active),
      'reserved' => Hours::format($total),
      'holds' => $holds,
      'conflicts' => $conflicts,
    ];
  }

  /**
   * Loads records fresh from storage without entity access.
   *
   * @param string $type
   *   Entity type id.
   * @param array<string, string> $conditions
   *   Property conditions.
   *
   * @return \Drupal\Core\Entity\EntityInterface[]
   *   Loaded records.
   */
  private function load(string $type, array $conditions): array {
    $storage = $this->entities->getStorage($type);
    $storage->resetCache();
    return $storage->loadByProperties($conditions);
  }

}
