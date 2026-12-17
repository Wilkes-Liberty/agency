<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency_credential\Exception\CredentialRefusal;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Shared kernel fixture for credential storage and actions.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class CredentialKernelTestBase extends KernelTestBase {

  /**
   * Synthetic person bound to the participant account.
   */
  protected const PERSON = '00000000-0000-4000-8000-00000000c001';

  /**
   * Synthetic person bound to the other participant account.
   */
  protected const OTHER_PERSON = '00000000-0000-4000-8000-00000000c002';

  /**
   * Synthetic File Gate object reference.
   */
  protected const EVIDENCE = '00000000-0000-4000-8000-00000000f001';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'options',
    'taxonomy',
    'key',
    'encrypt',
    'audit_chain',
    'field_guard',
    'agency',
    'agency_credential',
  ];

  /**
   * Participant bound to PERSON.
   */
  protected User $participant;

  /**
   * Participant bound to OTHER_PERSON.
   */
  protected User $otherParticipant;

  /**
   * Account holding the explicit verify grant.
   */
  protected User $verifier;

  /**
   * Account holding the explicit maintenance grant.
   */
  protected User $maintainer;

  /**
   * Synthetic credential kind term id.
   */
  protected int $kind;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    if ($container->hasDefinition('agency_credential.commands')) {
      $container->register('agency.person_binding', SyntheticPrincipal::class)
        ->addArgument(new Reference('state'))
        ->addArgument(new Reference('current_user'));
      $container->register('datetime.time', SyntheticClock::class)
        ->addArgument(new Reference('request_stack'));
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('agency_credential');
    $this->installEntitySchema('agency_credential_verification');
    $this->installSchema('agency_credential', [
      'agency_credential_outbox',
      'agency_credential_intent',
      'agency_credential_head',
    ]);
    $this->installConfig(['system', 'user', 'audit_chain', 'agency_credential']);
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'credential_verifier',
      'label' => 'Credential verifier',
      'permissions' => ['verify agency credentials'],
    ])->save();
    Role::create([
      'id' => 'credential_maintainer',
      'label' => 'Credential maintainer',
      'permissions' => ['expire agency credentials'],
    ])->save();
    $this->participant = $this->account('example-participant');
    $this->otherParticipant = $this->account('example-other-participant');
    $this->verifier = $this->account('example-verifier', ['credential_verifier']);
    $this->maintainer = $this->account('example-maintainer', ['credential_maintainer']);
    $this->bind([
      (int) $this->participant->id() => self::PERSON,
      (int) $this->otherParticipant->id() => self::OTHER_PERSON,
    ]);
    $term = Term::create([
      'vid' => 'agency_credential_kind',
      'name' => 'Example license',
    ]);
    $term->save();
    $this->kind = (int) $term->id();
    $this->actAs($this->participant);
  }

  /**
   * Creates an active synthetic account.
   *
   * @param string $name
   *   Account name.
   * @param list<string> $roles
   *   Role ids.
   */
  protected function account(string $name, array $roles = []): User {
    $account = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => $roles,
    ]);
    $account->save();
    return $account;
  }

  /**
   * Replaces the synthetic principal bindings.
   *
   * @param array<int, string> $map
   *   Person UUIDs keyed by uid.
   */
  protected function bind(array $map): void {
    $this->container->get('state')->set(SyntheticPrincipal::KEY, $map);
  }

  /**
   * Moves the synthetic clock forward.
   */
  protected function advance(int $seconds): void {
    SyntheticClock::$offset += $seconds;
  }

  /**
   * Sets the current account.
   */
  protected function actAs(User $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * A valid synthetic claim payload for PERSON.
   *
   * @param array<string, mixed> $overrides
   *   Field overrides.
   *
   * @return array<string, mixed>
   *   Submit input.
   */
  protected function claim(array $overrides = []): array {
    $now = $this->container->get('datetime.time')->getCurrentTime();
    return $overrides + [
      'person_uuid' => self::PERSON,
      'kind' => $this->kind,
      'issuer' => 'Example licensing board',
      'scope' => 'Example region',
      'valid_from' => $now - 86400,
      'valid_until' => $now + 86400 * 365,
      'evidence_reference' => self::EVIDENCE,
      'evidence_digest' => hash('sha256', 'evidence-v1'),
    ];
  }

  /**
   * A valid decision payload for a digest.
   *
   * @return array<string, mixed>
   *   Verify or reject input.
   */
  protected function ruling(string $digest): array {
    return [
      'evidence_digest' => $digest,
      'source' => 'issuer_registry',
      'scope' => 'Example region',
    ];
  }

  /**
   * Asserts a callable refuses with an allowlisted reason.
   */
  protected function assertRefusal(string $reason, callable $action): void {
    try {
      $action();
      $this->fail('The action must refuse with ' . $reason . '.');
    }
    catch (CredentialRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Counts stored rows of an entity type without entity access.
   */
  protected function rowCount(string $type): int {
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
      ->select('agency_credential_outbox', 'o')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Whether a service id is registered.
   */
  protected function hasService(string $id): bool {
    return in_array($id, $this->container->getServiceIds(), TRUE);
  }

}
