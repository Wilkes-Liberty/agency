<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency\Evidence\MinimizedOutbox;
use Drupal\agency_availability\Entity\Availability;
use Drupal\agency_availability\Entity\AvailabilityHold;
use Drupal\agency_availability\Exception\AvailabilityRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Coordinator actions placeHold and releaseHold.
 *
 * A hold is tentative. It is not an assignment and grants nothing. Holds are
 * never resolved automatically; conflicts are a read projection.
 */
final class HoldAvailability {

  /**
   * Shared idempotency and transaction boundary.
   */
  private readonly IntentLedger $ledger;

  public function __construct(
    Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly CoordinatorAccess $coordinators,
    private readonly MinimizedOutbox $outbox,
    private readonly TimeInterface $time,
  ) {
    $this->ledger = new IntentLedger($database);
  }

  /**
   * Places a hold on one current offer for one engagement or opportunity.
   *
   * @param array<string, mixed> $input
   *   The availability_uuid, exactly one of engagement_uuid or
   *   opportunity_uuid, quantity (hours reserved from the offer's capacity),
   *   reason and expires (Unix seconds). Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function place(array $input, string $key): array {
    $now = $this->time->getCurrentTime();
    IntentLedger::assertRequest($input, $key, [
      'availability_uuid',
      'engagement_uuid',
      'opportunity_uuid',
      'quantity',
      'reason',
      'expires',
    ], $now);
    $coordinator = $this->coordinators->coordinator();
    $actor = CoordinatorAccess::actorHash($coordinator);
    $semantic = $this->holdInput($input, $now);
    $intent = IntentLedger::intent($actor, 'placeHold', $semantic['availability_uuid'], $key);
    $hash = IntentLedger::fingerprint($semantic);
    return $this->ledger->transact(function () use ($intent, $hash, $semantic, $coordinator, $actor): array {
      $replay = $this->ledger->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->hold($replay['entity_id']);
        return $replay;
      }
      if (!$this->ledger->lock('agency_availability', $semantic['availability_uuid'])) {
        throw new AvailabilityRefusal('not_found');
      }
      $storage = $this->entities->getStorage('agency_availability');
      $storage->resetCache();
      $loaded = $storage->loadByProperties(['uuid' => $semantic['availability_uuid']]);
      $offer = $loaded ? reset($loaded) : NULL;
      if (!$offer instanceof Availability) {
        throw new AvailabilityRefusal('not_found');
      }
      // Criterion offer_is_current_and_not_withdrawn over hold_availability.
      $now = $this->time->getCurrentTime();
      if ($offer->readState($now) !== 'offered') {
        throw new AvailabilityRefusal('offer_not_current');
      }
      // Criterion hold_within_remaining_capacity over hold_availability.
      // The offer row is locked, so concurrent holds are counted in order.
      $capacity = $offer->scalar('capacity');
      $reserved = [$semantic['quantity']];
      $holds = $this->entities->getStorage('agency_availability_hold');
      $holds->resetCache();
      foreach ($holds->loadByProperties(['availability_uuid' => $offer->uuid()]) as $placed) {
        if ($placed instanceof AvailabilityHold && $placed->readState($now) === 'placed') {
          $reserved[] = $placed->reservedHours($capacity);
        }
      }
      if (Hours::exceeds(Hours::sum($reserved), $capacity)) {
        throw new AvailabilityRefusal('capacity_exceeded');
      }
      $hold = $this->entities->getStorage('agency_availability_hold')->create(
        $semantic + [
          'coordinator_uid' => $coordinator->id(),
          'status' => 'placed',
        ],
      );
      if (!$hold instanceof AvailabilityHold) {
        throw new AvailabilityRefusal('failed');
      }
      $hold->save();
      return $this->finish('placeHold', $hold, $actor, $intent, $hash);
    });
  }

  /**
   * Releases a placed hold, including one on a withdrawn or stale offer.
   *
   * @param array<string, mixed> $input
   *   hold_uuid. Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function release(array $input, string $key): array {
    $now = $this->time->getCurrentTime();
    IntentLedger::assertRequest($input, $key, ['hold_uuid'], $now);
    $coordinator = $this->coordinators->coordinator();
    $actor = CoordinatorAccess::actorHash($coordinator);
    $uuid = IntentLedger::uuid($input, 'hold_uuid');
    $intent = IntentLedger::intent($actor, 'releaseHold', $uuid, $key);
    $hash = IntentLedger::fingerprint(['hold_uuid' => $uuid]);
    return $this->ledger->transact(function () use ($intent, $hash, $uuid, $actor): array {
      $replay = $this->ledger->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->hold($replay['entity_id']);
        return $replay;
      }
      if (!$this->ledger->lock('agency_availability_hold', $uuid)) {
        throw new AvailabilityRefusal('not_found');
      }
      $hold = $this->hold($uuid);
      if ($hold->readState($this->time->getCurrentTime()) !== 'placed') {
        throw new AvailabilityRefusal('not_found');
      }
      $hold->set('status', 'released');
      $hold->save();
      return $this->finish('releaseHold', $hold, $actor, $intent, $hash);
    });
  }

  /**
   * Validates the hold reference, quantity, reason and expiry.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param int $now
   *   The current instant.
   *
   * @return array<string, int|string>
   *   Canonical write input.
   */
  private function holdInput(array $input, int $now): array {
    $offer = IntentLedger::uuid($input, 'availability_uuid');
    $has_engagement = array_key_exists('engagement_uuid', $input);
    if ($has_engagement === array_key_exists('opportunity_uuid', $input)) {
      throw new AvailabilityRefusal('invalid');
    }
    $field = $has_engagement ? 'engagement_uuid' : 'opportunity_uuid';
    $reason = $input['reason'] ?? NULL;
    if (!is_string($reason) || trim($reason) === ''
      || mb_strlen(trim($reason)) > 255 || str_contains($reason, "\0")) {
      throw new AvailabilityRefusal('invalid');
    }
    $expires = $input['expires'] ?? NULL;
    if (!is_int($expires) || $expires <= $now) {
      throw new AvailabilityRefusal('invalid');
    }
    return [
      'availability_uuid' => $offer,
      $field => IntentLedger::uuid($input, $field),
      'quantity' => Hours::canonical($input['quantity'] ?? NULL),
      'reason' => trim($reason),
      'expires' => $expires,
    ];
  }

  /**
   * Loads a hold by UUID, fresh from storage.
   */
  private function hold(string $uuid): AvailabilityHold {
    $storage = $this->entities->getStorage('agency_availability_hold');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $hold = $loaded ? reset($loaded) : NULL;
    if (!$hold instanceof AvailabilityHold) {
      throw new AvailabilityRefusal('not_found');
    }
    return $hold;
  }

  /**
   * Writes required evidence and the intent row; returns the receipt.
   *
   * @return array<string, mixed>
   *   Minimal receipt.
   */
  private function finish(
    string $operation,
    AvailabilityHold $hold,
    string $actor,
    string $intent,
    string $hash,
  ): array {
    $event = $this->outbox->recordRequired('agency_availability_hold', (string) $hold->uuid(), NULL, $operation, $actor, $hold->scalar('status'));
    $receipt = [
      'id' => $event,
      'entity_id' => $hold->uuid(),
      'effective_at' => $this->time->getCurrentTime(),
      'state' => $hold->scalar('status'),
    ];
    $this->ledger->record($intent, $hash, $receipt);
    return $receipt;
  }

}
