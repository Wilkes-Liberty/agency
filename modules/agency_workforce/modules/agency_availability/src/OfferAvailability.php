<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency_availability\Entity\Availability;
use Drupal\agency_availability\Exception\AvailabilityRefusal;
use Drupal\agency_staff\Entity\InternalRecord;
use Drupal\agency_staff\Identity\IdentityProviderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Participant actions offerAvailability and withdrawAvailability.
 *
 * The caller is an entitled principal: a fresh host identity with an active,
 * exact principal binding to a person. Offers are written for that person
 * only. An offer is not a commitment and not an assignment.
 */
final class OfferAvailability {

  /**
   * Shared idempotency and transaction boundary.
   */
  private readonly IntentLedger $ledger;

  public function __construct(
    Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly IdentityProviderInterface $identity,
    private readonly AvailabilityOutbox $outbox,
    private readonly TimeInterface $time,
  ) {
    $this->ledger = new IntentLedger($database);
  }

  /**
   * Offers a window of capacity for the caller's own person record.
   *
   * @param array<string, mixed> $input
   *   window_start, window_end and fresh_until (Unix seconds), capacity
   *   (positive decimal string or integer) and timezone (IANA identifier).
   *   Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function offer(array $input, string $key): array {
    $now = $this->time->getCurrentTime();
    IntentLedger::assertRequest($input, $key, [
      'window_start',
      'window_end',
      'capacity',
      'timezone',
      'fresh_until',
    ], $now);
    [$person, $actor] = $this->participant();
    $semantic = $this->offerInput($input, $now);
    $intent = IntentLedger::intent($actor, 'offerAvailability', '', $key);
    $hash = IntentLedger::fingerprint($semantic);
    return $this->ledger->transact(function () use ($intent, $hash, $semantic, $person, $actor): array {
      $replay = $this->ledger->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->ownOffer($replay['entity_id'], $person);
        return $replay;
      }
      $offer = $this->entities->getStorage('agency_availability')->create(
        $semantic + ['person_uuid' => $person, 'status' => 'offered'],
      );
      if (!$offer instanceof Availability) {
        throw new AvailabilityRefusal('failed');
      }
      $offer->save();
      return $this->finish('offerAvailability', $offer, $actor, $intent, $hash);
    });
  }

  /**
   * Withdraws one of the caller's own offers. Holds are not released.
   *
   * @param array<string, mixed> $input
   *   availability_uuid. Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function withdraw(array $input, string $key): array {
    $now = $this->time->getCurrentTime();
    IntentLedger::assertRequest($input, $key, ['availability_uuid'], $now);
    [$person, $actor] = $this->participant();
    $uuid = IntentLedger::uuid($input, 'availability_uuid');
    $intent = IntentLedger::intent($actor, 'withdrawAvailability', $uuid, $key);
    $hash = IntentLedger::fingerprint(['availability_uuid' => $uuid]);
    return $this->ledger->transact(function () use ($intent, $hash, $uuid, $person, $actor): array {
      $replay = $this->ledger->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->ownOffer($replay['entity_id'], $person);
        return $replay;
      }
      if (!$this->ledger->lock('agency_availability', $uuid)) {
        throw new AvailabilityRefusal('not_found');
      }
      $offer = $this->ownOffer($uuid, $person);
      $state = $offer->readState($this->time->getCurrentTime());
      if ($state === 'withdrawn' || $state === 'expired') {
        throw new AvailabilityRefusal('not_found');
      }
      $offer->set('status', 'withdrawn');
      $offer->save();
      return $this->finish('withdrawAvailability', $offer, $actor, $intent, $hash);
    });
  }

  /**
   * Resolves the entitled principal's person, or refuses.
   *
   * @return array{0: string, 1: string}
   *   Person UUID and opaque actor hash.
   */
  private function participant(): array {
    $principal = $this->identity->current();
    if ($principal === NULL) {
      throw new AvailabilityRefusal('identity_unavailable');
    }
    if (!$principal->active) {
      throw new AvailabilityRefusal('forbidden');
    }
    $storage = $this->entities->getStorage('agency_principal');
    $storage->resetCache();
    $bindings = $storage->loadByProperties([
      'principal_key' => $principal->key(),
    ]);
    $binding = $bindings ? reset($bindings) : NULL;
    if (!$binding instanceof InternalRecord
      || $binding->scalar('status') !== 'active'
      || $binding->scalar('issuer') !== $principal->issuer
      || $binding->scalar('subject') !== $principal->subject) {
      throw new AvailabilityRefusal('forbidden');
    }
    $person = $binding->scalar('person_uuid');
    if ($person === ''
      || !$this->entities->getStorage('agency_person')
        ->loadByProperties(['uuid' => $person])) {
      throw new AvailabilityRefusal('forbidden');
    }
    return [$person, hash('sha256', 'participant:' . $principal->key())];
  }

  /**
   * Loads an offer owned by the person, hiding other people's offers.
   */
  private function ownOffer(string $uuid, string $person): Availability {
    $storage = $this->entities->getStorage('agency_availability');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $offer = $loaded ? reset($loaded) : NULL;
    if (!$offer instanceof Availability
      || !hash_equals($offer->scalar('person_uuid'), $person)) {
      throw new AvailabilityRefusal('not_found');
    }
    return $offer;
  }

  /**
   * Validates the offer window, capacity, timezone and freshness.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param int $now
   *   The current instant.
   *
   * @return array<string, int|string>
   *   Canonical write input.
   */
  private function offerInput(array $input, int $now): array {
    foreach (['window_start', 'window_end', 'fresh_until'] as $field) {
      if (!isset($input[$field]) || !is_int($input[$field])
        || $input[$field] < 0) {
        throw new AvailabilityRefusal('invalid');
      }
    }
    $start = $input['window_start'];
    $end = $input['window_end'];
    $fresh = $input['fresh_until'];
    // The window must still be open and ordered. Freshness must be in the
    // future and cannot outlive the window it describes.
    if ($start >= $end || $end <= $now || $fresh <= $now || $fresh > $end) {
      throw new AvailabilityRefusal('invalid');
    }
    $timezone = $input['timezone'] ?? NULL;
    if (!is_string($timezone)
      || !in_array($timezone, \DateTimeZone::listIdentifiers(), TRUE)) {
      throw new AvailabilityRefusal('invalid');
    }
    return [
      'window_start' => $start,
      'window_end' => $end,
      'fresh_until' => $fresh,
      'timezone' => $timezone,
      'capacity' => $this->capacity($input['capacity'] ?? NULL),
    ];
  }

  /**
   * Canonicalizes a required positive decimal capacity.
   */
  private function capacity(mixed $value): string {
    if (is_int($value)) {
      $raw = (string) $value;
    }
    elseif (is_string($value)) {
      $raw = $value;
    }
    else {
      throw new AvailabilityRefusal('invalid');
    }
    if (!preg_match('/^\d{1,15}(\.\d{1,4})?$/', $raw)
      || preg_match('/^0+(\.0+)?$/', $raw)) {
      throw new AvailabilityRefusal('invalid');
    }
    return $raw;
  }

  /**
   * Writes required evidence and the intent row; returns the receipt.
   *
   * @return array<string, mixed>
   *   Minimal receipt.
   */
  private function finish(
    string $operation,
    Availability $offer,
    string $actor,
    string $intent,
    string $hash,
  ): array {
    $event = $this->outbox->recordRequired($operation, (string) $offer->uuid(), $actor);
    $receipt = [
      'id' => $event,
      'entity_id' => $offer->uuid(),
      'effective_at' => $this->time->getCurrentTime(),
      'state' => $offer->scalar('status'),
    ];
    $this->ledger->record($intent, $hash, $receipt);
    return $receipt;
  }

}
