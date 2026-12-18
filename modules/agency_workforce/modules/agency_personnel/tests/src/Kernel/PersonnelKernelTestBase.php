<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_personnel\Kernel;

use Drupal\agency_personnel\Entity\Arrangement;
use Drupal\agency_personnel\Exception\ArrangementRefusal;
use Drupal\agency_staff\Identity\Principal;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\agency\Fixtures\DiscoveryIdentityFixture;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared kernel fixture for arrangements and correction requests.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class PersonnelKernelTestBase extends KernelTestBase {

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
    'agency_agreement',
    'agency_personnel',
  ];

  /**
   * Coordinator with the explicit coordination grant only.
   */
  protected User $coordinator;

  /**
   * Second coordinator, used for amendments by someone else.
   */
  protected User $secondCoordinator;

  /**
   * Reviewer with the explicit review grant only.
   */
  protected User $reviewer;

  /**
   * Account holding both grants.
   */
  protected User $dualGrant;

  /**
   * Synthetic subject person UUID bound to the fixture principal.
   */
  protected string $person;

  /**
   * Synthetic person with no bound principal.
   */
  protected string $otherPerson;

  /**
   * Synthetic agreement UUID.
   */
  protected string $agreement;

  /**
   * Test identity provider.
   */
  protected DiscoveryIdentityFixture $identity;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $types = [
      'agency_person',
      'agency_principal',
      'agency_agreement',
      'agency_arrangement',
      'agency_correction_request',
    ];
    foreach ($types as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('agency', ['agency_correction_outbox', 'agency_correction_intent']);
    $this->installSchema('agency_personnel', ['agency_arrangement_outbox', 'agency_arrangement_intent']);
    $this->installConfig(['system', 'user', 'audit_chain']);
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'arrangement_coordinator',
      'label' => 'Arrangement coordinator',
      'permissions' => ['coordinate agency personnel arrangements'],
    ])->save();
    Role::create([
      'id' => 'arrangement_reviewer',
      'label' => 'Arrangement reviewer',
      'permissions' => ['review agency personnel arrangements'],
    ])->save();
    $this->coordinator = $this->account('example-coordinator', ['arrangement_coordinator']);
    $this->secondCoordinator = $this->account('example-coordinator-two', ['arrangement_coordinator']);
    $this->reviewer = $this->account('example-reviewer', ['arrangement_reviewer']);
    $this->dualGrant = $this->account('example-dual', ['arrangement_coordinator', 'arrangement_reviewer']);
    $entities = $this->container->get('entity_type.manager');
    $person = $entities->getStorage('agency_person')->create(['display_name' => 'Example Person']);
    $person->save();
    $this->person = (string) $person->uuid();
    $other = $entities->getStorage('agency_person')->create(['display_name' => 'Example Other']);
    $other->save();
    $this->otherPerson = (string) $other->uuid();
    $principal = new Principal('https://identity.example.test', 'person-one');
    $entities->getStorage('agency_principal')->create([
      'principal_key' => $principal->key(),
      'issuer' => $principal->issuer,
      'subject' => $principal->subject,
      'person_uuid' => $this->person,
      'status' => 'active',
    ])->save();
    $agreement = $entities->getStorage('agency_agreement')->create(['status' => 'draft']);
    $agreement->save();
    $this->agreement = (string) $agreement->uuid();
    $this->identity = new DiscoveryIdentityFixture();
    $this->container->set('agency_staff.identity', $this->identity);
    $this->actAs($this->coordinator);
  }

  /**
   * Creates an active account with roles.
   *
   * @param string $name
   *   Account name.
   * @param string[] $roles
   *   Role ids.
   */
  protected function account(string $name, array $roles = []): User {
    $account = User::create(['name' => $name, 'status' => 1, 'roles' => $roles]);
    $account->save();
    return $account;
  }

  /**
   * Switches the current account.
   */
  protected function actAs(User $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Valid propose input for the bound subject.
   *
   * @param array<string, mixed> $overrides
   *   Replacements.
   *
   * @return array<string, mixed>
   *   Input.
   */
  protected function proposal(array $overrides = []): array {
    return $overrides + [
      'person_uuid' => $this->person,
      'kind' => 'consultant',
      'effective_from' => 1767225600,
      'owner_uid' => (int) $this->coordinator->id(),
      'agreement_uuid' => $this->agreement,
      'sources' => [
        'kind' => ['kind' => 'file_gate', 'reference' => '00000000-0000-4000-8000-00000000f001'],
        'effective_from' => ['kind' => 'agreement', 'reference' => $this->agreement],
        'owner_uid' => ['kind' => 'attested'],
        'agreement_uuid' => ['kind' => 'attested'],
      ],
    ];
  }

  /**
   * Proposes as the coordinator and returns the receipt.
   *
   * @return array<string, mixed>
   *   Receipt.
   */
  protected function propose(array $overrides = [], string $key = 'propose-key-1'): array {
    $this->actAs($this->coordinator);
    return $this->commands()->propose($this->proposal($overrides), $key)['receipt'];
  }

  /**
   * The arrangement command service.
   */
  protected function commands(): object {
    return $this->container->get('agency_personnel.arrangements');
  }

  /**
   * Loads the current arrangement revision.
   */
  protected function arrangement(string $uuid): Arrangement {
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_arrangement');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $arrangement = reset($loaded);
    $this->assertInstanceOf(Arrangement::class, $arrangement);
    return $arrangement;
  }

  /**
   * Asserts a callable refuses with the reason.
   */
  protected function assertRefused(string $reason, callable $call): void {
    try {
      $call();
      $this->fail('The action must refuse with ' . $reason . '.');
    }
    catch (ArrangementRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Counts rows in a table.
   */
  protected function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * Revision ids of one arrangement, oldest first.
   *
   * @return int[]
   *   Revision ids.
   */
  protected function revisions(string $uuid): array {
    $id = $this->arrangement($uuid)->id();
    return array_map('intval', $this->container->get('database')
      ->select('agency_arrangement_revision', 'r')
      ->fields('r', ['revision_id'])
      ->condition('id', $id)
      ->orderBy('revision_id')
      ->execute()
      ->fetchCol());
  }

}
