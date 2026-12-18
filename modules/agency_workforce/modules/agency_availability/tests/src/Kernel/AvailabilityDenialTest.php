<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\agency_staff\Identity\Principal;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Deny paths for the four availability actions. Each refusal writes nothing.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityDenialTest extends AvailabilityKernelTestBase {

  /**
   * Criterion offer_is_current_and_not_withdrawn: a stale offer is refused.
   */
  public function testHoldOnStaleOfferIsRefused(): void {
    $offer = $this->offer('stale-offer-key');
    $this->clock->now = self::NOW + 86400 * 2;
    $this->asCoordinator();
    $this->assertRefused('offer_not_current', fn () => $this->container
      ->get('agency_availability.holds')
      ->place($this->holdInput($offer, ['expires' => self::NOW + 86400 * 4]), 'stale-hold-key'));
    $this->assertSame(0, $this->rows('agency_availability_hold'));
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * Criterion offer_is_current_and_not_withdrawn: a withdrawn offer is refused.
   */
  public function testHoldOnWithdrawnOfferIsRefused(): void {
    $offer = $this->offer('gone-offer-key');
    $this->container->get('agency_availability.offers')
      ->withdraw(['availability_uuid' => $offer], 'gone-withdraw-key');
    $this->asCoordinator();
    $this->assertRefused('offer_not_current', fn () => $this->container
      ->get('agency_availability.holds')
      ->place($this->holdInput($offer), 'gone-hold-key'));
    $this->assertSame(0, $this->rows('agency_availability_hold'));
  }

  /**
   * A participant without the local grant cannot place or release a hold.
   */
  public function testParticipantCannotPlaceOrReleaseHolds(): void {
    $offer = $this->offer('self-offer-key');
    $hold = $this->hold('self-hold-key', $offer);
    $this->asParticipant();
    $holds = $this->container->get('agency_availability.holds');
    $this->assertRefused('forbidden', fn () => $holds
      ->place($this->holdInput($offer), 'self-place-key'));
    $this->assertRefused('forbidden', fn () => $holds
      ->release(['hold_uuid' => $hold], 'self-release-key'));
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $hold));
  }

  /**
   * Anonymous, user 1 and a host-ineligible coordinator are refused.
   */
  public function testCoordinatorGrantAndEligibilityAreRequired(): void {
    $offer = $this->offer('grant-offer-key');
    $holds = $this->container->get('agency_availability.holds');
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertRefused('forbidden', fn () => $holds
      ->place($this->holdInput($offer), 'grant-anon-key'));
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $this->container->get('current_user')->setAccount($admin);
    $this->assertRefused('forbidden', fn () => $holds
      ->place($this->holdInput($offer), 'grant-admin-key'));
    $this->asCoordinator();
    $this->identity->eligible = FALSE;
    $this->assertRefused('forbidden', fn () => $holds
      ->place($this->holdInput($offer), 'grant-ineligible-key'));
    $this->assertSame(0, $this->rows('agency_availability_hold'));
  }

  /**
   * Another person cannot withdraw an offer and cannot learn it exists.
   */
  public function testCrossPersonWithdrawIsNotFound(): void {
    $offer = $this->offer('owner-offer-key');
    $other = new Principal('https://identity.example.test', 'person-two');
    $this->bindPrincipal($other);
    $this->asParticipant($other);
    $offers = $this->container->get('agency_availability.offers');
    $this->assertRefused('not_found', fn () => $offers
      ->withdraw(['availability_uuid' => $offer], 'other-withdraw-key'));
    $this->assertRefused('not_found', fn () => $offers
      ->withdraw(['availability_uuid' => '00000000-0000-4000-8000-0000000000ff'], 'other-missing-key'));
    $this->assertSame('offered', $this->storedStatus('agency_availability', $offer));
  }

  /**
   * Offers need a fresh identity with an active exact binding.
   */
  public function testParticipantIdentityIsRequired(): void {
    $offers = $this->container->get('agency_availability.offers');
    $this->identity->principal = NULL;
    $this->assertRefused('identity_unavailable', fn () => $offers
      ->offer($this->offerInput(), 'identity-none-key'));
    $this->identity->principal = new Principal('https://identity.example.test', 'person-one', FALSE);
    $this->assertRefused('forbidden', fn () => $offers
      ->offer($this->offerInput(), 'identity-inactive-key'));
    $this->identity->principal = new Principal('https://identity.example.test', 'unbound');
    $this->assertRefused('forbidden', fn () => $offers
      ->offer($this->offerInput(), 'identity-unbound-key'));
    $this->assertSame(0, $this->rows('agency_availability'));
  }

  /**
   * Window, freshness, capacity and timezone are validated before writing.
   */
  public function testWindowAndTimezoneValidation(): void {
    $offers = $this->container->get('agency_availability.offers');
    $cases = [
      'inverted' => ['window_start' => self::NOW + 900, 'window_end' => self::NOW + 600],
      'empty' => ['window_start' => self::NOW + 600, 'window_end' => self::NOW + 600],
      'ended' => ['window_start' => self::NOW - 900, 'window_end' => self::NOW],
      'stale' => ['fresh_until' => self::NOW],
      'outlives' => ['fresh_until' => self::NOW + 86400 * 9],
      'string-time' => ['window_start' => (string) (self::NOW + 600)],
      'offset' => ['timezone' => '+05:00'],
      'abbreviation' => ['timezone' => 'EST5EDT-X'],
      'unknown-zone' => ['timezone' => 'Mars/Olympus_Mons'],
      'zero' => ['capacity' => '0'],
      'negative' => ['capacity' => '-1'],
      'precise' => ['capacity' => '1.00001'],
      'float' => ['capacity' => 1.5],
    ];
    foreach ($cases as $name => $override) {
      $this->assertRefused('invalid', fn () => $offers
        ->offer($this->offerInput($override), 'validate-' . $name . '-key'));
    }
    $missing = $this->offerInput();
    unset($missing['timezone']);
    $this->assertRefused('invalid', fn () => $offers->offer($missing, 'validate-missing-key'));
    $this->assertSame(0, $this->rows('agency_availability'));
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * Hold input names one offer, exactly one target, a reason and an expiry.
   */
  public function testHoldInputValidation(): void {
    $offer = $this->offer('shape-offer-key');
    $this->asCoordinator();
    $holds = $this->container->get('agency_availability.holds');
    $both = $this->holdInput($offer, ['opportunity_uuid' => '00000000-0000-4000-8000-00000000f001']);
    $neither = $this->holdInput($offer);
    unset($neither['engagement_uuid']);
    $cases = [
      'both' => $both,
      'neither' => $neither,
      'blank-reason' => $this->holdInput($offer, ['reason' => '  ']),
      'past-expiry' => $this->holdInput($offer, ['expires' => self::NOW]),
      'no-quantity' => $this->holdInput($offer, ['quantity' => NULL]),
      'zero-quantity' => $this->holdInput($offer, ['quantity' => '0']),
      'negative-quantity' => $this->holdInput($offer, ['quantity' => '-1']),
      'float-quantity' => $this->holdInput($offer, ['quantity' => 1.5]),
      'bad-offer' => $this->holdInput('not-a-uuid'),
      'unknown-field' => $this->holdInput($offer, ['assignment_uuid' => $offer]),
    ];
    foreach ($cases as $name => $input) {
      $this->assertRefused('invalid', fn () => $holds->place($input, 'shape-' . $name . '-key'));
    }
    $this->assertRefused('not_found', fn () => $holds
      ->place($this->holdInput('00000000-0000-4000-8000-0000000000fe'), 'shape-missing-key'));
    $this->assertSame(0, $this->rows('agency_availability_hold'));
  }

  /**
   * A hold reserves hours; one that exceeds the remaining capacity is refused.
   *
   * Failure modes: holds overcommit an offer, a refused hold is stored, or
   * released and expired holds keep reserving capacity.
   */
  public function testHoldBeyondRemainingCapacityIsRefused(): void {
    $offer = $this->offer('reserve-offer-key');
    $first = $this->hold('reserve-first-key', $offer, ['quantity' => '12']);
    $this->assertRefused('capacity_exceeded', fn () => $this->hold('reserve-over-key', $offer, ['quantity' => '8.0001']));
    $this->assertSame(1, $this->rows('agency_availability_hold'));
    $this->hold('reserve-exact-key', $offer, ['quantity' => '8']);
    $this->assertRefused('capacity_exceeded', fn () => $this->hold('reserve-full-key', $offer, ['quantity' => '0.0001']));

    // Releasing a hold frees its hours.
    $this->container->get('agency_availability.holds')
      ->release(['hold_uuid' => $first], 'reserve-release-key');
    $this->hold('reserve-after-release-key', $offer, ['quantity' => '12', 'expires' => self::NOW + 3600]);

    // An expired hold reserves nothing.
    $this->clock->now = self::NOW + 7200;
    $this->hold('reserve-after-expiry-key', $offer, ['quantity' => '12']);
    $this->assertSame(4, $this->rows('agency_availability_hold'));
  }

  /**
   * Tenant arguments, passed deadlines and malformed keys are refused first.
   */
  public function testRequestEnvelopeDenials(): void {
    $offers = $this->container->get('agency_availability.offers');
    $this->assertRefused('forbidden', fn () => $offers
      ->offer($this->offerInput(['tenant' => 'other']), 'envelope-tenant-key'));
    $this->assertRefused('timeout', fn () => $offers
      ->offer($this->offerInput(['not_after' => self::NOW]), 'envelope-timeout-key'));
    $this->assertRefused('invalid', fn () => $offers->offer($this->offerInput(), 'short'));
    $this->assertSame(0, $this->rows('agency_availability'));
  }

  /**
   * Released and expired holds are terminal; a withdrawn offer stays withdrawn.
   */
  public function testTerminalStatesAreNotReopened(): void {
    $offer = $this->offer('terminal-offer-key');
    $hold = $this->hold('terminal-hold-key', $offer);
    $holds = $this->container->get('agency_availability.holds');
    $holds->release(['hold_uuid' => $hold], 'terminal-release-key');
    $this->assertRefused('not_found', fn () => $holds
      ->release(['hold_uuid' => $hold], 'terminal-again-key'));

    $expiring = $this->hold('terminal-expiring-key', $offer, ['expires' => self::NOW + 60]);
    $this->clock->now = self::NOW + 60;
    $this->assertRefused('not_found', fn () => $holds
      ->release(['hold_uuid' => $expiring], 'terminal-expired-key'));
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $expiring));

    $this->asParticipant();
    $offers = $this->container->get('agency_availability.offers');
    $offers->withdraw(['availability_uuid' => $offer], 'terminal-withdraw-key');
    $this->assertRefused('not_found', fn () => $offers
      ->withdraw(['availability_uuid' => $offer], 'terminal-rewithdraw-key'));
  }

}
