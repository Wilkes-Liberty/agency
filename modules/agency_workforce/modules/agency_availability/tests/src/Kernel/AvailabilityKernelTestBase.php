<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\agency_availability\Exception\AvailabilityRefusal;
use Drupal\agency_staff\Identity\Principal;
use Drupal\agency_staff\Storage\DomainStore;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\agency\Fixtures\DiscoveryIdentityFixture;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared kernel fixture: one participant, one coordinator, a settable clock.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class AvailabilityKernelTestBase extends KernelTestBase {

  /**
   * Synthetic start instant.
   */
  protected const NOW = 1800000000;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'filter',
    'key',
    'encrypt',
    'audit_chain',
    'field_guard',
    'agency',
    'agency_staff',
    'agency_availability',
  ];

  /**
   * Explicitly granted coordinator, distinct from uid 1.
   */
  protected User $coordinator;

  /**
   * Participant's Drupal account; it holds no coordinator grant.
   */
  protected User $participantAccount;

  /**
   * Trusted identity port double.
   */
  protected DiscoveryIdentityFixture $identity;

  /**
   * Settable clock.
   */
  protected AvailabilityClock $clock;

  /**
   * The participant's person UUID.
   */
  protected string $person;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    foreach (DomainStore::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    $this->installEntitySchema('agency_availability');
    $this->installEntitySchema('agency_availability_hold');
    $this->installSchema('agency_availability', [
      'agency_availability_outbox',
      'agency_availability_intent',
    ]);
    $this->installConfig(['system', 'user', 'audit_chain']);
    $this->clock = new AvailabilityClock(self::NOW);
    $this->container->set('datetime.time', $this->clock);
    $this->identity = new DiscoveryIdentityFixture();
    $this->container->set('agency_staff.identity', $this->identity);
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'availability_coordinator',
      'label' => 'Availability coordinator',
      'permissions' => ['coordinate agency availability holds'],
    ])->save();
    $this->coordinator = User::create([
      'name' => 'example-availability-coordinator',
      'status' => 1,
      'roles' => ['availability_coordinator'],
    ]);
    $this->coordinator->save();
    $this->participantAccount = User::create([
      'name' => 'example-participant',
      'status' => 1,
    ]);
    $this->participantAccount->save();
    $this->person = $this->bindPrincipal($this->identity->principal);
    $this->asParticipant();
  }

  /**
   * Creates a person and an active exact binding for a principal.
   *
   * @return string
   *   The person UUID.
   */
  protected function bindPrincipal(Principal $principal): string {
    $entities = $this->container->get('entity_type.manager');
    $person = $entities->getStorage('agency_person')->create([
      'display_name' => 'Example Person',
      'contact_kind' => 'email',
      'contact_value' => 'person@example.test',
    ]);
    $person->save();
    $entities->getStorage('agency_principal')->create([
      'principal_key' => $principal->key(),
      'issuer' => $principal->issuer,
      'subject' => $principal->subject,
      'person_uuid' => $person->uuid(),
      'status' => 'active',
    ])->save();
    return (string) $person->uuid();
  }

  /**
   * Acts as the participant (identity port principal, no Drupal grant).
   */
  protected function asParticipant(?Principal $principal = NULL): void {
    $this->container->get('current_user')->setAccount($this->participantAccount);
    if ($principal !== NULL) {
      $this->identity->principal = $principal;
    }
  }

  /**
   * Acts as the explicitly granted coordinator.
   */
  protected function asCoordinator(): void {
    $this->container->get('current_user')->setAccount($this->coordinator);
  }

  /**
   * A valid synthetic offer payload, relative to the clock.
   *
   * @param array<string, mixed> $overrides
   *   Field overrides.
   *
   * @return array<string, mixed>
   *   offerAvailability input.
   */
  protected function offerInput(array $overrides = []): array {
    return $overrides + [
      'window_start' => self::NOW + 86400,
      'window_end' => self::NOW + 86400 * 8,
      'capacity' => '20',
      'timezone' => 'America/New_York',
      'fresh_until' => self::NOW + 86400 * 2,
    ];
  }

  /**
   * Offers as the current participant and returns the offer UUID.
   */
  protected function offer(string $key, array $overrides = []): string {
    $result = $this->container->get('agency_availability.offers')
      ->offer($this->offerInput($overrides), $key);
    return $result['receipt']['entity_id'];
  }

  /**
   * A valid synthetic hold payload.
   *
   * @return array<string, mixed>
   *   placeHold input.
   */
  protected function holdInput(string $offer, array $overrides = []): array {
    // A NULL override removes that field from the payload.
    return array_filter($overrides + [
      'availability_uuid' => $offer,
      'engagement_uuid' => '00000000-0000-4000-8000-00000000e001',
      'quantity' => '8',
      'reason' => 'Synthetic staffing review',
      'expires' => self::NOW + 86400 * 3,
    ], static fn ($value): bool => $value !== NULL);
  }

  /**
   * Places a hold as the coordinator and returns the hold UUID.
   */
  protected function hold(string $key, string $offer, array $overrides = []): string {
    $this->asCoordinator();
    $result = $this->container->get('agency_availability.holds')
      ->place($this->holdInput($offer, $overrides), $key);
    return $result['receipt']['entity_id'];
  }

  /**
   * Asserts a callable refuses with one reason.
   */
  protected function assertRefused(string $reason, callable $action): void {
    try {
      $action();
      $this->fail('The action must refuse with ' . $reason . '.');
    }
    catch (AvailabilityRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Counts stored rows of a type without entity access.
   */
  protected function rows(string $type): int {
    return (int) $this->container->get('entity_type.manager')
      ->getStorage($type)
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /**
   * Counts outbox rows.
   */
  protected function evidenceCount(): int {
    return (int) $this->container->get('database')
      ->select('agency_availability_outbox', 'o')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Stored status of one record, read past the entity cache.
   */
  protected function storedStatus(string $table, string $uuid): string {
    return (string) $this->container->get('database')
      ->select($table, 't')
      ->fields('t', ['status'])
      ->condition('uuid', $uuid)
      ->execute()
      ->fetchField();
  }

}
