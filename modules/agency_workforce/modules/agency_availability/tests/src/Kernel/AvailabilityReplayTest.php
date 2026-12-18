<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\agency_availability\Entity\Availability;
use Drupal\key\Entity\Key;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Replay, payload drift, evidence-failure rollback and stale-cache writers.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityReplayTest extends AvailabilityKernelTestBase {

  /**
   * The same key and payload return the original receipt for every action.
   */
  public function testReplayReturnsOriginalReceipts(): void {
    $offers = $this->container->get('agency_availability.offers');
    $first = $offers->offer($this->offerInput(), 'replay-offer-key');
    $this->assertSame($first, $offers->offer($this->offerInput(), 'replay-offer-key'));
    $offer = $first['receipt']['entity_id'];

    $this->asCoordinator();
    $holds = $this->container->get('agency_availability.holds');
    $placed = $holds->place($this->holdInput($offer), 'replay-hold-key');
    $this->assertSame($placed, $holds->place($this->holdInput($offer), 'replay-hold-key'));
    $hold = $placed['receipt']['entity_id'];
    $released = $holds->release(['hold_uuid' => $hold], 'replay-release-key');
    $this->assertSame($released, $holds->release(['hold_uuid' => $hold], 'replay-release-key'));

    $this->asParticipant();
    $withdrawn = $offers->withdraw(['availability_uuid' => $offer], 'replay-withdraw-key');
    $this->assertSame($withdrawn, $offers->withdraw(['availability_uuid' => $offer], 'replay-withdraw-key'));

    $this->assertSame(1, $this->rows('agency_availability'));
    $this->assertSame(1, $this->rows('agency_availability_hold'));
    $this->assertSame(4, $this->evidenceCount());
  }

  /**
   * A reused key with a different payload is refused and writes nothing.
   */
  public function testReplayWithDriftedPayloadIsRefused(): void {
    $offers = $this->container->get('agency_availability.offers');
    $offer = $this->offer('drift-offer-key');
    $this->assertRefused('invalid', fn () => $offers
      ->offer($this->offerInput(['capacity' => '21']), 'drift-offer-key'));
    $this->asCoordinator();
    $holds = $this->container->get('agency_availability.holds');
    $holds->place($this->holdInput($offer), 'drift-hold-key');
    $this->assertRefused('invalid', fn () => $holds
      ->place($this->holdInput($offer, ['reason' => 'Changed']), 'drift-hold-key'));
    $this->assertSame(1, $this->rows('agency_availability'));
    $this->assertSame(1, $this->rows('agency_availability_hold'));
    $this->assertSame(2, $this->evidenceCount());
  }

  /**
   * A replay after authority is lost is refused, not answered.
   */
  public function testReplayRechecksAuthority(): void {
    $offer = $this->offer('authority-offer-key');
    $this->hold('authority-hold-key', $offer);
    $this->coordinator->removeRole('availability_coordinator');
    $this->coordinator->save();
    $this->assertRefused('forbidden', fn () => $this->container
      ->get('agency_availability.holds')
      ->place($this->holdInput($offer), 'authority-hold-key'));
    $this->asParticipant();
    $this->identity->principal = NULL;
    $this->assertRefused('identity_unavailable', fn () => $this->container
      ->get('agency_availability.offers')
      ->offer($this->offerInput(), 'authority-offer-key'));
  }

  /**
   * Missing evidence storage rolls back the offer, hold and intent rows.
   */
  public function testEvidenceFailureRollsBackEveryWrite(): void {
    $offer = $this->offer('rollback-offer-key');
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_availability_outbox', 'agency_availability_outbox_hidden');
    try {
      $this->assertRefused('failed', fn () => $this->container
        ->get('agency_availability.offers')
        ->offer($this->offerInput(), 'rollback-second-key'));
      $this->assertRefused('failed', fn () => $this->container
        ->get('agency_availability.offers')
        ->withdraw(['availability_uuid' => $offer], 'rollback-withdraw-key'));
      $this->asCoordinator();
      $this->assertRefused('failed', fn () => $this->container
        ->get('agency_availability.holds')
        ->place($this->holdInput($offer), 'rollback-hold-key'));
    }
    finally {
      $schema->renameTable('agency_availability_outbox_hidden', 'agency_availability_outbox');
    }
    $this->assertSame(1, $this->rows('agency_availability'));
    $this->assertSame('offered', $this->storedStatus('agency_availability', $offer));
    $this->assertSame(0, $this->rows('agency_availability_hold'));
    $intents = (int) $this->container->get('database')
      ->select('agency_availability_intent', 'i')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(1, $intents);
  }

  /**
   * The criterion reads the committed row, not a cached offered entity.
   *
   * Another writer commits the withdrawal after this process cached the
   * offer as offered. placeHold must still refuse.
   */
  public function testHoldReadsCommittedOfferNotCache(): void {
    $offer = $this->offer('cache-offer-key');
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_availability');
    $cached = $storage->loadByProperties(['uuid' => $offer]);
    $entity = reset($cached);
    $this->assertInstanceOf(Availability::class, $entity);
    $this->assertSame('offered', $entity->get('status')->value);
    $this->container->get('database')->update('agency_availability')
      ->fields(['status' => 'withdrawn'])
      ->condition('uuid', $offer)
      ->execute();
    $this->asCoordinator();
    $this->assertRefused('offer_not_current', fn () => $this->container
      ->get('agency_availability.holds')
      ->place($this->holdInput($offer), 'cache-hold-key'));
  }

  /**
   * Outbox rows drain through Audit Chain once, after commit.
   */
  public function testDrainDeliversCommittedEvidenceOnce(): void {
    $this->installSchema('audit_chain', [
      'audit_chain_log',
      'audit_chain_mutex',
      'audit_chain_recovery',
      'audit_chain_checkpoint',
      'audit_chain_witness_receipt',
    ]);
    $this->container->get('database')->insert('audit_chain_mutex')
      ->fields(['id' => 1, 'locked' => 1])
      ->execute();
    Key::create([
      'id' => 'availability_test',
      'label' => 'Synthetic availability test key',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'synthetic-availability-test-key'],
    ])->save();
    $this->config('audit_chain.settings')->set('hash_key', 'availability_test')->save();
    $offer = $this->offer('drain-offer-key');
    $this->hold('drain-hold-key', $offer);
    $outbox = $this->container->get('agency_availability.outbox');
    $this->assertSame(2, $outbox->drain());
    $this->assertSame(0, $outbox->drain());
    $pending = (int) $this->container->get('database')
      ->select('agency_availability_outbox', 'o')
      ->isNull('delivered')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $pending);
    $this->assertSame(2, (int) $this->container->get('database')
      ->select('audit_chain_log', 'l')
      ->countQuery()
      ->execute()
      ->fetchField());
    $this->assertTrue($this->container->get('audit_chain.logger')->verify()['ok']);
  }

}
