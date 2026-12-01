<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\WorkforceIntegration;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Flood\MemoryBackend;
use Drupal\Core\Flood\FloodInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\agency_workforce\Audit\PersonnelAccessAuditor;
use Drupal\agency_personnel_audit_test\SyntheticPersonnelAuditor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Ported protected reads and permission changes against real signed storage.
 *
 * Failure cases: denied/allowed conflation, value disclosure, lost field union,
 * wrong subject, definition-level noise, key outage, and duplicate role events.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PersonnelAccessAuditTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'entity_test',
    'field_guard',
    'key',
    'encrypt',
    'audit_chain',
    'agency',
    'agency_workforce',
    'agency_personnel_audit_test',
  ];

  /**
   * The adapter under test.
   */
  private PersonnelAccessAuditor $auditor;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Drupal 11.4 system_schema() no longer ships a flood table.
    $container->register('flood', MemoryBackend::class)
      ->addArgument(new Reference('request_stack'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
    $this->installSchema('audit_chain', ['audit_chain_log', 'audit_chain_mutex']);
    $this->container->get('database')->insert('audit_chain_mutex')
      ->fields(['id' => 1, 'locked' => 1])
      ->execute();
    $this->installConfig(['field_guard', 'audit_chain']);
    $this->installSigningKey();

    foreach (['field_guarded_a', 'field_guarded_b', 'field_open'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'entity_test',
        'type' => 'string',
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'entity_test',
        'bundle' => 'entity_test',
        'label' => $name,
      ])->save();
    }

    $this->config('field_guard.settings')
      ->set('protected', [
        'entity_test' => [
          'entity_test' => [
            'field_guarded_a' => [
              'view' => 'manage staff documents',
              'edit' => 'manage staff documents',
            ],
            'field_guarded_b' => [
              'view' => 'manage staff documents',
              'edit' => 'manage staff documents',
            ],
          ],
        ],
      ])
      ->save();

    $this->createUser([], 'root', TRUE);
    $this->auditor = $this->container->get('agency_personnel_audit_test.auditor');
  }

  /**
   * N protected fields on one subject become one chain row; verify() holds.
   */
  public function testMultipleProtectedFieldsProduceOneRow(): void {
    $account = $this->createUser(['manage staff documents']);
    $this->setCurrentUser($account);

    $entity = EntityTest::create([
      'name' => 'subject',
      'field_guarded_a' => 'secret-a',
      'field_guarded_b' => 'secret-b',
      'field_open' => 'public',
    ]);
    $entity->save();

    $this->assertFalse(
      $entity->get('field_guarded_a')->access('view', $account, TRUE)->isForbidden(),
    );
    $this->assertFalse(
      $entity->get('field_guarded_b')->access('view', $account, TRUE)->isForbidden(),
    );
    $entity->get('field_open')->access('view', $account, TRUE);

    $this->assertSame(1, $this->auditor->pendingReadCount());
    $this->assertSame(1, $this->auditor->flushReads());

    $rows = $this->rows(PersonnelAccessAuditor::OP_READ);
    $this->assertCount(1, $rows);
    $this->assertSame(PersonnelAccessAuditor::CHANNEL, $rows[0]->channel);
    $this->assertSame('entity_test', $rows[0]->entity_type);
    $this->assertSame((string) $entity->id(), $rows[0]->entity_id);

    $meta = $this->container->get('audit_chain.logger')
      ->decodeMetadata((string) $rows[0]->metadata);
    $this->assertSame(['field_guarded_a', 'field_guarded_b'], $meta['fields']);
    $this->assertSame((int) $account->id(), $meta['actor_uid']);
    $this->assertContains($meta['request_channel'], ['cookie', 'cli']);
    $this->assertArrayNotHasKey('value', $meta);
    $this->assertStringNotContainsString('secret-a', (string) $rows[0]->metadata);
    $this->assertStringNotContainsString('secret-b', (string) $rows[0]->metadata);

    $verify = $this->container->get('audit_chain.logger')->verify();
    $this->assertTrue($verify['ok']);
  }

  /**
   * A denied view writes identifiers; an unprotected field writes no row.
   */
  public function testDeniedWritesOneRowAndUnprotectedWritesNone(): void {
    $denied = $this->createUser();
    $this->setCurrentUser($denied);

    $entity = EntityTest::create([
      'name' => 'subject',
      'field_guarded_a' => 'secret-a',
      'field_open' => 'public',
    ]);
    $entity->save();

    $this->assertTrue(
      $entity->get('field_guarded_a')->access('view', $denied, TRUE)->isForbidden(),
    );
    $entity->get('field_open')->access('view', $denied, TRUE);

    $this->assertSame(0, $this->auditor->pendingReadCount());
    $this->assertSame(1, $this->auditor->pendingDeniedCount());
    $this->assertSame(1, $this->auditor->flushReads());

    $rows = $this->rows(PersonnelAccessAuditor::OP_READ_DENIED);
    $this->assertCount(1, $rows);
    $this->assertCount(0, $this->rows(PersonnelAccessAuditor::OP_READ));
    $meta = $this->container->get('audit_chain.logger')
      ->decodeMetadata((string) $rows[0]->metadata);
    $this->assertSame(['field_guarded_a'], $meta['fields']);
    $this->assertSame((int) $denied->id(), $meta['actor_uid']);
    $this->assertArrayNotHasKey('value', $meta);
    $this->assertStringNotContainsString('secret-a', (string) $rows[0]->metadata);
    $this->assertStringNotContainsString('public', (string) $rows[0]->metadata);

    $verify = $this->container->get('audit_chain.logger')->verify();
    $this->assertTrue($verify['ok']);
  }

  /**
   * Repeated denied reads of several fields on one subject stay one row.
   */
  public function testDeniedFieldsUnionPerActorAndSubject(): void {
    $denied = $this->createUser();
    $this->setCurrentUser($denied);
    $entity = EntityTest::create([
      'name' => 'subject',
      'field_guarded_a' => 'secret-a',
      'field_guarded_b' => 'secret-b',
    ]);
    $entity->save();

    $entity->get('field_guarded_a')->access('view', $denied, TRUE);
    $entity->get('field_guarded_b')->access('view', $denied, TRUE);
    $this->assertSame(1, $this->auditor->pendingDeniedCount());
    $this->assertSame(1, $this->auditor->flushReads());
    $this->assertCount(1, $this->rows(PersonnelAccessAuditor::OP_READ_DENIED));
  }

  /**
   * Non-SQL flood backends enforce the limit without a local flood table.
   */
  public function testNonSqlFloodBackendLimitsDeniedRows(): void {
    $database = $this->container->get('database');
    $this->assertFalse($database->schema()->tableExists('flood'));
    $memory = new MemoryBackend($this->container->get('request_stack'));
    $backend = $this->createMock(FloodInterface::class);
    $backend->method('isAllowed')->willReturnCallback($memory->isAllowed(...));
    $backend->method('register')->willReturnCallback($memory->register(...));
    $auditor = new SyntheticPersonnelAuditor(
      $this->container->get('field_guard.field_map'),
      $this->container->get('field_guard.host_chain_walker'),
      $this->container->get('audit_chain.logger'),
      $this->container->get('request_stack'),
      $backend,
      $this->container->get('logger.channel.default'),
      $this->container->get('field_guard.explicit_permission_checker'),
      $database,
    );
    $denied = $this->createUser();
    $this->setCurrentUser($denied);
    $entity = EntityTest::create(['name' => 'subject', 'field_guarded_a' => 'secret']);
    $entity->save();
    for ($attempt = 0; $attempt < 31; $attempt++) {
      $auditor->onDeniedValueAccess($entity, $denied, 'field_guarded_a');
      $this->assertSame($attempt < 30 ? 1 : 0, $auditor->flushReads());
    }
    $this->assertCount(30, $this->rows(PersonnelAccessAuditor::OP_READ_DENIED));
    $this->assertTrue($this->container->get('audit_chain.logger')->verify()['ok']);
  }

  /**
   * A missing signing key is reported and does not change the access verdict.
   */
  public function testKeyedFailureDoesNotBlockTheRead(): void {
    $this->config('audit_chain.settings')->set('hash_key', 'missing')->save();
    $account = $this->createUser(['manage staff documents']);
    $this->setCurrentUser($account);
    $entity = EntityTest::create([
      'name' => 'subject',
      'field_guarded_a' => 'secret-a',
    ]);
    $entity->save();

    $this->assertFalse(
      $entity->get('field_guarded_a')->access('view', $account, TRUE)->isForbidden(),
    );
    $this->assertSame(1, $this->auditor->pendingReadCount());
    $this->assertSame(0, $this->auditor->flushReads());
    $this->assertCount(0, $this->rows());
  }

  /**
   * Definition-level probes ($items = NULL) are not logged.
   */
  public function testDefinitionLevelCheckProducesNoRow(): void {
    $account = $this->createUser(['manage staff documents']);
    $this->setCurrentUser($account);
    $definition = $this->container->get('entity_field.manager')
      ->getFieldDefinitions('entity_test', 'entity_test')['field_guarded_a'];

    $this->container->get('entity_type.manager')
      ->getAccessControlHandler('entity_test')
      ->fieldAccess('view', $definition, $account, NULL, TRUE);

    $this->assertSame(0, $this->auditor->pendingReadCount());
    $this->assertSame(0, $this->auditor->pendingDeniedCount());
    $this->assertSame(0, $this->auditor->flushReads());
  }

  /**
   * A value-level edit (the profile UI) is logged as a field_read.
   */
  public function testEditAccessLogsAsRead(): void {
    $account = $this->createUser(['manage staff documents']);
    $this->setCurrentUser($account);
    $entity = EntityTest::create([
      'name' => 'subject',
      'field_guarded_a' => 'secret-a',
    ]);
    $entity->save();

    $this->assertFalse(
      $entity->get('field_guarded_a')->access('edit', $account, TRUE)->isForbidden(),
    );
    $this->assertSame(1, $this->auditor->pendingReadCount());
    $this->assertSame(1, $this->auditor->flushReads());
    $this->assertCount(1, $this->rows(PersonnelAccessAuditor::OP_READ));
  }

  /**
   * A profile field read names the profile owner as the subject.
   */
  public function testSubjectRootReadNamesTheSubject(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_guarded_p',
      'entity_type' => 'entity_test',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_guarded_p',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'label' => 'Guarded',
    ])->save();

    $protected = $this->config('field_guard.settings')->get('protected') ?? [];
    $protected['entity_test']['entity_test']['field_guarded_p'] = [
      'view' => 'manage staff documents',
      'edit' => 'manage staff documents',
    ];
    $this->config('field_guard.settings')->set('protected', $protected)->save();

    $owner = $this->createUser();
    $reader = $this->createUser(['manage staff documents']);
    $this->setCurrentUser($reader);
    $profile = EntityTest::create([
      'name' => 'synthetic personnel root',
      'user_id' => $owner->id(),
    ]);
    $profile->set('field_guarded_p', 'secret');
    $profile->save();

    $this->assertFalse(
      $profile->get('field_guarded_p')->access('view', $reader, TRUE)->isForbidden(),
    );
    $this->auditor->flushReads();
    $rows = $this->rows(PersonnelAccessAuditor::OP_READ);
    $this->assertCount(1, $rows);
    $meta = $this->container->get('audit_chain.logger')
      ->decodeMetadata((string) $rows[0]->metadata);
    $this->assertSame((int) $owner->id(), $meta['subject_uid']);
  }

  /**
   * A base field (NULL target bundle) does not throw or log.
   */
  public function testBaseFieldAccessDoesNotThrow(): void {
    $account = $this->createUser();
    $this->setCurrentUser($account);
    $entity = EntityTest::create(['name' => 'open']);
    $entity->save();
    $entity->get('name')->access('view', $account, TRUE);
    $this->assertSame(0, $this->auditor->pendingReadCount());
    $this->assertSame(0, $this->auditor->pendingDeniedCount());
    $this->assertSame(0, $this->auditor->flushReads());
  }

  /**
   * Granting or revoking a mapped document permission writes a row.
   */
  public function testGrantAndRevokeProduceRows(): void {
    $this->setCurrentUser($this->createUser());

    $role = Role::create([
      'id' => 'personnel_audit_test',
      'label' => 'Personnel audit test',
    ]);
    $role->grantPermission('manage staff documents');
    $role->save();

    $rows = $this->rows();
    $this->assertCount(1, $rows);
    $this->assertSame(PersonnelAccessAuditor::OP_GRANT, $rows[0]->operation);
    $this->assertSame('user_role', $rows[0]->entity_type);
    $this->assertSame('personnel_audit_test', $rows[0]->entity_id);
    $meta = $this->container->get('audit_chain.logger')
      ->decodeMetadata((string) $rows[0]->metadata);
    $this->assertSame('manage staff documents', $meta['permission']);

    $role->revokePermission('manage staff documents');
    $role->save();

    $rows = $this->rows();
    $this->assertCount(2, $rows);
    $this->assertSame(PersonnelAccessAuditor::OP_REVOKE, $rows[1]->operation);

    $verify = $this->container->get('audit_chain.logger')->verify();
    $this->assertTrue($verify['ok']);
  }

  /**
   * Installs a disposable signing key so personnel writes are keyed.
   */
  private function installSigningKey(): void {
    Key::create([
      'id' => 'test_signing',
      'label' => 'Test signing',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'test-only-signing-material'],
    ])->save();
    $this->config('audit_chain.settings')->set('hash_key', 'test_signing')->save();
  }

  /**
   * Stored rows in insertion order, optionally filtered by operation.
   *
   * @return list<object>
   *   The audit_chain_log rows.
   */
  private function rows(?string $operation = NULL): array {
    $query = $this->container->get('database')
      ->select('audit_chain_log', 'l')
      ->fields('l')
      ->orderBy('id');
    if ($operation !== NULL) {
      $query->condition('operation', $operation);
    }
    return $query->execute()->fetchAll();
  }

}
