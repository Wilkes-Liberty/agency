<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Offer, hold, release and withdraw, with minimized evidence per step.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityJourneyTest extends AvailabilityKernelTestBase {

  /**
   * The full journey writes one evidence row per transition and no extras.
   */
  public function testOfferHoldReleaseWithdrawJourney(): void {
    $offer = $this->offer('journey-offer-key');
    $this->assertSame('offered', $this->storedStatus('agency_availability', $offer));
    $hold = $this->hold('journey-hold-key', $offer);
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $hold));

    $holds = $this->container->get('agency_availability.holds');
    $released = $holds->release(['hold_uuid' => $hold], 'journey-release-key');
    $this->assertSame('released', $released['receipt']['state']);
    $this->assertSame('released', $this->storedStatus('agency_availability_hold', $hold));

    $this->asParticipant();
    $withdrawn = $this->container->get('agency_availability.offers')
      ->withdraw(['availability_uuid' => $offer], 'journey-withdraw-key');
    $this->assertSame('withdrawn', $withdrawn['receipt']['state']);
    $this->assertSame('withdrawn', $this->storedStatus('agency_availability', $offer));

    $statement = $this->container->get('database')
      ->select('agency_availability_outbox', 'o')
      ->fields('o')
      ->orderBy('recorded')
      ->execute();
    $rows = [];
    while ($row = $statement->fetchAssoc()) {
      $rows[] = $row;
    }
    $this->assertCount(4, $rows);
    $operations = [];
    foreach ($rows as $row) {
      $metadata = json_decode($row['metadata'], TRUE, 16, JSON_THROW_ON_ERROR);
      $operations[] = $metadata['operation'] . ':' . $metadata['state'];
      // The ontology's evidence fields; these records have no revisions.
      $this->assertNull($metadata['revision_id']);
      $this->assertSame([
        'event_id',
        'entity_type',
        'entity_uuid',
        'revision_id',
        'operation',
        'actor_hash',
        'state',
        'effective_at',
      ], array_keys($metadata));
      $encoded = $row['metadata'];
      // Reasons, references, capacity and the person never reach evidence.
      $this->assertStringNotContainsString('Synthetic staffing review', $encoded);
      $this->assertStringNotContainsString('00000000-0000-4000-8000-00000000e001', $encoded);
      $this->assertStringNotContainsString($this->person, $encoded);
      $this->assertStringNotContainsString('America/New_York', $encoded);
    }
    sort($operations);
    $this->assertSame([
      'offerAvailability:offered',
      'placeHold:placed',
      'releaseHold:released',
      'withdrawAvailability:withdrawn',
    ], $operations);
  }

  /**
   * Withdrawal keeps holds; they read as against a withdrawn offer.
   */
  public function testWithdrawalKeepsHoldsAndSurfacesThem(): void {
    $offer = $this->offer('keep-offer-key');
    $hold = $this->hold('keep-hold-key', $offer);
    $this->asParticipant();
    $this->container->get('agency_availability.offers')
      ->withdraw(['availability_uuid' => $offer], 'keep-withdraw-key');
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $hold));
    $this->assertSame(1, $this->rows('agency_availability_hold'));

    $this->asCoordinator();
    $projection = $this->container->get('agency_availability.capacity')->offer($offer);
    $this->assertSame('withdrawn', $projection['state']);
    $this->assertSame('withdrawn', $projection['holds'][0]['offer_state']);
    $this->assertSame([
      ['kind' => 'offer_withdrawn', 'hold_ids' => [$hold]],
    ], $projection['conflicts']);

    // A hold on a withdrawn offer can still be released.
    $released = $this->container->get('agency_availability.holds')
      ->release(['hold_uuid' => $hold], 'keep-release-key');
    $this->assertSame('released', $released['receipt']['state']);
  }

  /**
   * Enabling the module and using it creates no Discovery or user records.
   */
  public function testActionsDoNotCreateDiscoveryOrAccountRecords(): void {
    $before = [];
    foreach (['agency_discovery', 'agency_entitlement', 'agency_invitation', 'user'] as $type) {
      $before[$type] = $this->rows($type);
    }
    $offer = $this->offer('isolated-offer-key');
    $this->hold('isolated-hold-key', $offer);
    foreach ($before as $type => $count) {
      $this->assertSame($count, $this->rows($type), $type);
    }
  }

}
