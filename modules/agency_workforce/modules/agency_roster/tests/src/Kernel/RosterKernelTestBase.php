<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use Drupal\agency_roster\Entity\RosterParticipation;
use Drupal\agency_staff\Storage\DomainStore;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared kernel fixture for roster storage, actions and reads.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class RosterKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'key',
    'encrypt',
    'audit_chain',
    'field_guard',
    'options',
    'taxonomy',
    'agency',
    'agency_staff',
    'agency_roster',
  ];

  /**
   * Explicitly authorized coordinator, distinct from uid 1.
   */
  protected User $coordinator;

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
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('agency_roster_participation');
    $this->installSchema('agency_roster', [
      'agency_roster_outbox',
      'agency_roster_intent',
      'agency_roster_open',
    ]);
    $this->installConfig(['system', 'user', 'audit_chain']);
    $this->container->get('config.installer')->installOptionalConfig();
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'roster_coordinator',
      'label' => 'Roster coordinator',
      'permissions' => ['agency_roster.coordinate'],
    ])->save();
    $this->coordinator = $this->coordinatorAccount('example-roster-coordinator');
    $this->container->get('current_user')->setAccount($this->coordinator);
  }

  /**
   * Creates another account holding the explicit roster grant.
   */
  protected function coordinatorAccount(string $name): User {
    $account = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => ['roster_coordinator'],
    ]);
    $account->save();
    return $account;
  }

  /**
   * Creates an authenticated account that is not user 1 and has no grant.
   */
  protected function authenticatedUser(string $name = 'roster-reader'): User {
    $account = User::create([
      'name' => $name,
      'status' => 1,
    ]);
    $account->save();
    return $account;
  }

  /**
   * Creates a synthetic Discovery person and returns its UUID.
   */
  protected function person(string $uuid): string {
    $this->container->get('entity_type.manager')
      ->getStorage('agency_person')
      ->create([
        'uuid' => $uuid,
        'display_name' => 'Example participant',
        'contact_kind' => 'email',
        'contact_value' => 'participant@example.com',
      ])->save();
    return $uuid;
  }

  /**
   * Creates a Discovery relationship and entitlement for a person.
   *
   * @param string $person
   *   Person UUID.
   * @param string $state
   *   Relationship state.
   * @param string $entitlement
   *   Entitlement status.
   *
   * @return string
   *   Relationship UUID.
   */
  protected function relationship(
    string $person,
    string $state = 'moved_forward',
    string $entitlement = 'active',
  ): string {
    $entities = $this->container->get('entity_type.manager');
    $relationship = $entities->getStorage('agency_discovery')->create([
      'person_uuid' => $person,
      'principal_uuid' => '00000000-0000-4000-8000-0000000000f1',
      'owner_uid' => (int) $this->coordinator->id(),
      'state' => $state,
      'waiting_on' => 'agency',
      'version' => 1,
      'details' => '{}',
    ]);
    $relationship->save();
    $entities->getStorage('agency_entitlement')->create([
      'relationship_uuid' => $relationship->uuid(),
      'principal_uuid' => '00000000-0000-4000-8000-0000000000f1',
      'status' => $entitlement,
      'version' => 1,
      'readable_until' => 0,
      'details' => '{}',
    ])->save();
    return (string) $relationship->uuid();
  }

  /**
   * A person with an approved relationship, ready to join.
   */
  protected function approvedPerson(
    string $uuid = '00000000-0000-4000-8000-0000000000a1',
  ): string {
    $this->relationship($this->person($uuid));
    return $uuid;
  }

  /**
   * Creates a synthetic term and returns its id.
   */
  protected function term(
    string $name,
    string $vocabulary = RosterParticipation::REASON_VOCABULARY,
  ): int {
    $term = Term::create(['vid' => $vocabulary, 'name' => $name]);
    $term->save();
    return (int) $term->id();
  }

  /**
   * Valid joinRoster input for a person.
   *
   * @return array<string, mixed>
   *   Action input.
   */
  protected function joinInput(string $person, array $overrides = []): array {
    return $overrides + [
      'person_uuid' => $person,
      'owner_uid' => (int) $this->coordinator->id(),
      'effective_from' => 1700000000,
      'reason' => 'Approved for continuing participation.',
    ];
  }

  /**
   * Valid transition input for a participation at a revision.
   *
   * @return array<string, mixed>
   *   Action input.
   */
  protected function transitionInput(
    array $receipt,
    int $effective,
    string $reason = 'Synthetic transition reason.',
  ): array {
    return [
      'participation_uuid' => $receipt['participation_id'],
      'revision_id' => $receipt['revision_id'],
      'effective_at' => $effective,
      'reason' => $reason,
    ];
  }

  /**
   * Builds a synthetic participation without saving it.
   *
   * @param array<string, mixed> $overrides
   *   Field values.
   */
  protected function createParticipation(
    array $overrides = [],
  ): RosterParticipation {
    $participation = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation')
      ->create($overrides + [
        'person_uuid' => '00000000-0000-4000-8000-0000000000a9',
        'owner_uid' => (int) $this->coordinator->id(),
        'effective_from' => 1700000000,
        'status' => 'active',
        'revision_user' => (int) $this->coordinator->id(),
        'revision_created' => 1700000000,
        'revision_log_message' => 'Synthetic fixture.',
      ]);
    $this->assertInstanceOf(RosterParticipation::class, $participation);
    return $participation;
  }

  /**
   * Counts stored participations without using entity access.
   */
  protected function participationCount(): int {
    return (int) $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation')
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /**
   * Whether a service id is registered.
   *
   * PHPStan treats ContainerInterface::has() as false for unknown ids.
   */
  protected function hasService(string $id): bool {
    return in_array($id, $this->container->getServiceIds(), TRUE);
  }

}
