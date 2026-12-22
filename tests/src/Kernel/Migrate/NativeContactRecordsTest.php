<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\ContactRecords;
use Drupal\agency_commercial_contacts\NativeContactLookup;
use Drupal\agency_commercial_contacts\NativeSourceClaims;
use Drupal\agency_commercial_contacts\SourceClaimHistory;
use Drupal\agency_commercial_contacts\SourceClaimGuardInterface;
use Drupal\Core\Database\Connection;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency\Storage\TransactionBoundary;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\EntityStorageBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\mysql\Driver\Database\mysql\Connection as MysqlConnection;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Native contact commands preserve identity, policy and transactional evidence.
 *
 * Failure cases are listed in docs/NATIVE_CONTACT_WRITES.md before this case.
 * Policy and writer exclusion here are synthetic; this is not host acceptance.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class NativeContactRecordsTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'address',
  ];

  /**
   * Actual native create/edit, stale denial, callback refusal and rollback.
   */
  public function testNativeContactCommands(): void {
    $this->requireRowLockingDriver();
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->container->get('module_handler')->loadInclude('agency_commercial_contacts', 'install');
    agency_commercial_contacts_update_10002();
    $this->installSchema('agency_commercial_contacts', ['agency_organization_commerce', 'agency_contact_source_claim']);
    $database = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $authority = $this->container->get('agency_migrate.authority');
    $authority->register('crm', 'Synthetic native contact command qualification.');
    $database->update('agency_migrate_authority_state')->fields(['state' => 'agency', 'version' => 2])->condition('domain', 'crm')->execute();
    $this->container->set('agency_migrate.shared_identity_allocator', new SharedIdentityAllocator(
      $database, $authority, $this->container->get('agency_migrate.host_writer_fence'), [
        'crm_contacts' => [
          'domain' => 'crm',
          'owners' => ['organization', 'contact'],
          'id' => [
            'agency_migrate_legacy_item' => 'id',
            'agency_organization' => 'id',
            'agency_commercial_contact' => 'id',
          ],
          'revision' => [
            'agency_migrate_legacy_item_revision' => 'revision_id',
            'agency_organization_revision' => 'revision_id',
            'agency_commercial_contact_revision' => 'revision_id',
          ],
        ],
      ]));
    $manager->clearCachedDefinitions();
    $database->schema()->createTable('contact_command_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'uuid' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $tenant = '10000000-0000-4000-8000-000000000001';
    $policy = new class() {
      /**
       * Current synthetic policy result.
       */
      public bool $allowed = TRUE;

      /**
       * Injects same-transaction evidence failure.
       */
      public bool $failEvidence = FALSE;

      /**
       * Optional late identity mutation from the evidence adapter.
       */
      public bool $changeIdentity = FALSE;

      /**
       * Optional policy fault injection.
       */
      public ?\Closure $onAuthorize = NULL;

      /**
       * Optional selected-history mutation from the evidence adapter.
       */
      public ?\Closure $onEvidence = NULL;

      /**
       * Number of injected cache errors after a durable commit.
       */
      public int $cleanupFailures = 0;

      /**
       * Independent current client-link policy and late policy fault.
       */
      public bool $allowLink = TRUE;

      /**
       * Injects a current-policy change after the client was loaded.
       */
      public ?\Closure $onLink = NULL;

    };
    $validation = new RecordValidation(['agency_commercial_contact' => 'contact'],
      static fn($owner): bool => $owner !== NULL && $owner->isActive(),
      static fn(): bool => FALSE,
      static function (): void {});
    $writer = new ContactRecords($database, $manager, $this->container->get('current_user'), $tenant, $validation,
      function (CommercialContact $record, $actor, bool $agent) use ($policy): bool {
        if ($policy->onAuthorize !== NULL) {
          ($policy->onAuthorize)($record);
        }
        return $policy->allowed && (int) $actor->id() === (int) $this->operator->id() && !$agent;
      },
      function (CommercialContact $record) use ($database, $policy): void {
        $database->insert('contact_command_evidence')->fields(['uuid' => $record->uuid()])->execute();
        if ($policy->changeIdentity) {
          $database->update('users')->fields(['uuid' => '30000000-0000-4000-8000-000000000003'])
            ->condition('uid', $this->operator->id())->execute();
        }
        if ($policy->failEvidence) {
          throw new \LogicException('synthetic_evidence_failed');
        }
        if ($policy->onEvidence !== NULL) {
          ($policy->onEvidence)();
        }
      }, static function () use ($policy): bool {
        if ($policy->onLink !== NULL) {
          ($policy->onLink)();
        }
        return $policy->allowLink;
      }, static fn($client): bool => $client->isActive());
    $values = [
      'label' => 'Synthetic native contact',
      'owner' => $this->operator->id(),
      'email' => 'Person@Example.test',
      'source' => 'referral',
      'address' => [
        'country_code' => 'US',
        'administrative_area' => 'CA',
        'locality' => 'Example City',
        'postal_code' => '94105',
        'address_line1' => '123 Example Street',
        'given_name' => 'Ada',
        'family_name' => 'Example',
      ],
    ];
    $this->refused(fn() => $writer->create($values), 'contact_writer_unqualified');
    $this->container->set('agency_commercial_contacts.write_guard', $writer);
    $storage = $manager->getStorage('agency_commercial_contact');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $this->refused(fn() => $storage->create($values + ['tenant_uuid' => $tenant])->save(), 'contact_writer_unqualified');
    $this->refused(fn() => $writer->create($values + ['tenant_uuid' => $tenant]), 'contact_field_not_editable');
    $policy->allowed = FALSE;
    $this->refused(fn() => $writer->create($values), 'Commercial write is not permitted');
    $policy->allowed = TRUE;
    $this->refused(fn() => $writer->create($values, TRUE), 'Commercial write is not permitted');
    $count = static fn(string $table): int => (int) $database->select($table)->countQuery()->execute()->fetchField();
    $this->assertSame(0, $count('agency_commercial_contact'));
    $this->assertSame(0, $count('contact_command_evidence'));
    $contact = $writer->create($values);
    $id = (int) $contact->id();
    $revision = (int) $contact->getRevisionId();
    $lookup = new NativeContactLookup($database, $tenant, static function () use ($authority, $database): void {
      if (($authority->lockOperationAuthority($database, 'crm')['state'] ?? NULL) !== 'agency') {
        throw new \LogicException('synthetic_authority_denied');
      }
    });
    $match = $lookup->lookup('PERSON@example.test');
    $this->assertSame($id, $match['contact_id']);
    $this->assertSame('person', $match['contact_kind']);
    $this->assertSame($contact->uuid(), $match['contact_uuid']);
    $this->assertTrue($match['allow_opportunity']);
    $this->assertFalse($match['contact_allowed'], 'Unknown consent does not authorize contacting.');
    $database->schema()->createTable('native_claim_evidence', [
      'fields' => ['count' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $claimScope = ['host' => 'synthetic-host', 'tenant' => 'synthetic-tenant', 'tenant_uuid' => $tenant];
    $claimGuard = new class($database) implements SourceClaimGuardInterface {

      /**
       * Optional evidence failure or late stored-source mutation.
       */
      public ?\Closure $afterEvidence = NULL;

      public function __construct(private readonly Connection $database) {}

      /**
       * {@inheritdoc}
       */
      public function assertAccess(array $scope, string $operation, ?array $claims): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $scope, int $inserted): void {
        $this->database->insert('native_claim_evidence')->fields(['count' => $inserted])->execute();
        ($this->afterEvidence ?? static fn() => NULL)();
      }

    };
    $history = new SourceClaimHistory($database, $claimGuard);
    $claims = new NativeSourceClaims($database, $this->container->get('datetime.time'), $lookup, $history, $claimScope);
    $source = ['token' => 'synthetic:claim-1', 'data' => ['email' => 'PERSON@example.test', 'name' => 'Claimed name']];
    $read = static function () use (&$source): array {
      return $source;
    };
    $this->assertSame($match, $claims->fromSource($read));
    $this->assertSame($match, $claims->fromSource($read));
    $this->assertSame(1, $count('agency_contact_source_claim'));
    $this->assertSame(1, $count('native_claim_evidence'));
    $retained = json_decode($history->readContact($claimScope, $id)[0]['claims'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('Claimed name', $retained['name']);
    $this->assertTrue($retained['conflict']);
    $source['token'] = 'synthetic:claim-2';
    $claimGuard->afterEvidence = static function (): void {
      throw new \LogicException('synthetic_evidence_failed');
    };
    $this->refused(fn() => $claims->fromSource($read), 'synthetic_evidence_failed');
    $this->assertSame(1, $count('agency_contact_source_claim'));
    $this->assertSame(1, $count('native_claim_evidence'));
    $claimGuard->afterEvidence = static function () use (&$source): void {
      $source['data']['name'] = 'Changed stored source';
    };
    $this->refused(fn() => $claims->fromSource($read), 'contact_claim_source_changed');
    $this->assertSame(1, $count('agency_contact_source_claim'));
    $this->assertSame(1, $count('native_claim_evidence'));
    $claimGuard->afterEvidence = NULL;
    $this->assertNull($claims->fromSource(static fn() => NULL));
    $source['token'] = 'synthetic:claim-3';
    $reloads = 0;
    $reread = static function () use ($database, $source, &$reloads): array {
      if (++$reloads === 2) {
        $database->update('agency_contact_source_claim')->fields(['claims' => '{}'])
          ->condition('source_uuid', $source['token'])->execute();
      }
      return $source;
    };
    $this->refused(fn() => $claims->fromSource($reread), 'contact_claims_changed');
    $this->assertSame(1, $count('agency_contact_source_claim'));
    $this->assertSame(1, $count('native_claim_evidence'));
    $database->update('agency_commercial_contact')->fields(['contact_restriction' => 'do_not_contact'])->condition('id', $id)->execute();
    $this->assertTrue($lookup->lookup('person@example.test')['do_not_contact']);
    $database->update('agency_commercial_contact')->fields(['contact_restriction' => $contact->get('contact_restriction')->value])->condition('id', $id)->execute();
    $database->update('agency_commercial_contact')->fields(['tenant_uuid' => '20000000-0000-4000-8000-000000000002'])->condition('id', $id)->execute();
    $this->assertNull($lookup->lookup('person@example.test'));
    $database->update('agency_commercial_contact')->fields(['tenant_uuid' => $tenant])->condition('id', $id)->execute();
    $database->update('agency_migrate_authority_state')->fields(['state' => 'legacy'])->condition('domain', 'crm')->execute();
    $this->refused(fn() => $lookup->lookup('person@example.test'), 'synthetic_authority_denied');
    $database->update('agency_migrate_authority_state')->fields(['state' => 'agency'])->condition('domain', 'crm')->execute();
    $checks = 0;
    $changing = new NativeContactLookup($database, $tenant, static function () use ($database, $id, &$checks): void {
      if (++$checks === 2) {
        $database->update('agency_commercial_contact')->fields(['contact_restriction' => 'do_not_contact'])->condition('id', $id)->execute();
      }
    });
    $this->refused(fn() => $changing->lookup('person@example.test'), 'contact_selection_changed');
    $this->assertFalse($lookup->lookup('person@example.test')['do_not_contact'], 'A failed read restores its callback mutation.');
    $connection = Database::getConnectionInfo('default')['default'];
    Database::addConnectionInfo('contact_lookup_busy', 'default', $connection);
    $other = Database::getConnection('default', 'contact_lookup_busy');
    $busy = $other->startTransaction();
    try {
      $locked = $other->select('agency_commercial_contact', 'c')->fields('c', ['id']);
      $locked->condition('id', $id)->forUpdate();
      $locked->execute()->fetchField();
      $started = microtime(TRUE);
      try {
        $lookup->lookup('person@example.test');
        $this->fail('A busy match must refuse without waiting on the contact writer.');
      }
      catch (DatabaseExceptionWrapper $error) {
        // MariaDB reports NOWAIT with the lock-wait code 1205, so also prove
        // the refusal did not wait for the default lock timeout.
        $this->assertLessThan(5, microtime(TRUE) - $started, 'A busy match must refuse immediately.');
        // NOWAIT refusals: PostgreSQL 55P03, MySQL 3572, MariaDB 1205.
        $code = match (TRUE) {
          $database->driver() === 'pgsql' => '55P03',
          $database instanceof MysqlConnection && $database->isMariaDb() => '1205',
          default => '3572',
        };
        $this->assertStringContainsString($code, $error->getMessage());
      }
    }
    finally {
      $busy->rollBack();
      unset($busy);
      Database::removeConnection('contact_lookup_busy');
    }
    $this->assertSame($id, $lookup->lookup('person@example.test')['contact_id'], 'Releasing the writer permits a fresh retry.');
    $this->assertSame('person@example.test', $contact->get('email')->value);
    $this->assertSame('Person@Example.test', $contact->get('email_original')->value);
    $this->assertSame($this->operator->uuid(), $contact->get('owner_uuid')->value);
    $this->assertSame($this->operator->uuid(), $contact->get('revision_user_uuid')->value);
    $this->assertSame(1, $count('contact_command_evidence'));
    $updated = $writer->update($id, $revision, ['label' => 'Revised native contact'], FALSE, 'Correct label');
    $this->assertSame($contact->uuid(), $updated->uuid());
    $this->assertSame($storage->loadRevision($revision)->get('address')->getValue(), $updated->get('address')->getValue());
    $this->assertGreaterThan($revision, (int) $updated->getRevisionId());
    $this->assertSame('Synthetic native contact', $storage->loadRevision($revision)->label());
    $this->refused(fn() => $writer->update($id, $revision, ['label' => 'Stale']), 'This record changed');
    $this->refused(fn() => $updated->save(), 'contact_writer_unqualified');
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['person_uuid' => $tenant]), 'contact_field_not_editable');
    $before = $this->counts();
    $policy->failEvidence = TRUE;
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['label' => 'No evidence']), 'synthetic_evidence_failed');
    $policy->failEvidence = FALSE;
    $policy->onEvidence = static function () use ($database, $updated): void {
      $database->update('agency_commercial_contact_revision')->fields(['label' => 'Changed predecessor'])
        ->condition('revision_id', $updated->getRevisionId())->execute();
    };
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['label' => 'Attempted update']), 'contact_storage_changed');
    $policy->onEvidence = NULL;
    $this->assertSame('Revised native contact', $storage->loadRevision($updated->getRevisionId())->label());
    $this->assertSame($before, $this->counts());
    $policy->changeIdentity = TRUE;
    $this->refused(fn() => $writer->create($values), 'contact_identity_changed');
    $policy->changeIdentity = FALSE;
    $this->assertSame($this->operator->uuid(), $database->select('users')->fields('users', ['uuid'])
      ->condition('uid', $this->operator->id())->execute()->fetchField());
    $this->container->set('agency_migrate_test.contact_presave', static function (CommercialContact $record) use ($tenant): void {
      $record->set('person_uuid', $tenant);
    });
    $this->refused(fn() => $writer->create($values), 'contact_storage_changed');
    $this->container->set('agency_migrate_test.contact_presave', static function (CommercialContact $record): void {
      $record->set('label', '0123');
    });
    $this->refused(fn() => $writer->create(['label' => '123'] + $values), 'contact_storage_changed');
    $this->container->set('agency_migrate_test.contact_presave', static function (): void {});
    $this->container->set('agency_migrate_test.contact_insert', static function (CommercialContact $record) use ($database, $tenant): void {
      foreach (['agency_commercial_contact', 'agency_commercial_contact_revision'] as $table) {
        $database->update($table)->fields(['person_uuid' => $tenant])->condition('id', $record->id())->execute();
      }
    });
    $this->refused(fn() => $writer->create($values), 'contact_storage_changed');
    $this->container->set('agency_migrate_test.contact_insert', static function (): void {});
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $writer->update($id, (int) $updated->getRevisionId(), ['label' => 'Rolled back']);
    $outer->rollBack();
    unset($outer);
    $this->assertSame('Revised native contact', $storage->loadUnchanged($id)->label());
    $this->assertSame($before, $this->counts());
    $policy->onAuthorize = static function (CommercialContact $record): void {
      $record->get('address')->first()->set('address_line2', 'Unapproved addition');
    };
    $this->refused(fn() => $writer->create($values), 'contact_callback_changed');
    $policy->onAuthorize = static fn(CommercialContact $record) => $record->set('person_uuid', $tenant);
    $this->refused(fn() => $writer->create($values), 'contact_callback_changed');
    $policy->onAuthorize = fn() => $writer->create($values);
    $this->refused(fn() => $writer->create($values), 'contact_writer_reentrant');
    $replacement = NULL;
    $policy->onAuthorize = static function () use ($database, &$replacement): void {
      $transactions = $database->transactionManager();
      if (!$transactions instanceof TransactionManagerBase) {
        throw new \LogicException('Synthetic transaction manager unavailable.');
      }
      $stack = TransactionBoundary::stack($transactions);
      foreach (array_reverse($stack, preserve_keys: TRUE) as $scopeId => $item) {
        $transactions->rollback($item->name, $scopeId);
      }
      $replacement = $database->startTransaction();
    };
    $this->refused(fn() => $writer->create($values), 'contact_transaction_changed');
    $replacement?->rollBack();
    unset($replacement);
    $policy->onAuthorize = NULL;
    $this->assertSame(1, $count('agency_commercial_contact'));
    $this->assertSame($before, $this->counts());
    // A partially populated merge edge is still a tombstone for ordinary edits.
    foreach (['agency_commercial_contact', 'agency_commercial_contact_revision'] as $table) {
      $database->update($table)->fields(['merged_into_kind' => 'organization'])
        ->condition('id', $id)->condition('revision_id', $updated->getRevisionId())->execute();
    }
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['label' => 'Tombstone']), 'Merged contacts are tombstones');
    foreach (['agency_commercial_contact', 'agency_commercial_contact_revision'] as $table) {
      $database->update($table)->fields([
        'merged_into_kind' => NULL,
        'tenant_uuid' => '20000000-0000-4000-8000-000000000002',
      ])->condition('id', $id)->condition('revision_id', $updated->getRevisionId())->execute();
    }
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['label' => 'Foreign']), 'CRM record is not editable');
    $unqualifiedManager = $this->createMock(EntityTypeManagerInterface::class);
    $unqualifiedManager->method('getStorage')->willReturn(SqlContentEntityStorage::createInstance(
      $this->container, $manager->getDefinition('agency_commercial_contact')));
    $unqualified = new ContactRecords($database, $unqualifiedManager, $this->container->get('current_user'),
      $tenant, $validation, static fn(): bool => TRUE, static function (): void {});
    $this->refused(fn() => $unqualified->create($values), 'contact_storage_unqualified');
    Database::addConnectionInfo('contact_command_other', 'default', $database->getConnectionOptions());
    try {
      $otherConnection = new ContactRecords(Database::getConnection('default', 'contact_command_other'), $manager,
        $this->container->get('current_user'), $tenant, $validation, static fn(): bool => TRUE, static function (): void {});
      $this->refused(fn() => $otherConnection->create($values), 'contact_storage_unqualified');
    }
    finally {
      Database::removeConnection('contact_command_other');
    }
    // A cleanup backend fault after commit must not invite a duplicate retry.
    $memory = new \ReflectionProperty(EntityStorageBase::class, 'memoryCache');
    $originalMemory = $memory->getValue($storage);
    $faultingMemory = $this->createMock(MemoryCacheInterface::class);
    $faultingMemory->method('delete')->willReturnCallback(static function () use ($database, $policy): void {
      if (!$database->inTransaction()) {
        $policy->cleanupFailures++;
        throw new \RuntimeException('synthetic_post_commit_cache_failure');
      }
    });
    $memory->setValue($storage, $faultingMemory);
    $cleanupLog = tempnam(sys_get_temp_dir(), 'agency-contact-cleanup-');
    if ($cleanupLog === FALSE) {
      throw new \RuntimeException('Synthetic cleanup log unavailable.');
    }
    $originalLog = ini_set('error_log', $cleanupLog);
    try {
      $committed = $writer->create($values);
      $this->assertSame(1, $policy->cleanupFailures);
      $this->assertSame(2, $count('agency_commercial_contact'));
      $this->assertSame($committed->uuid(), $database->select('agency_commercial_contact')->fields('agency_commercial_contact', ['uuid'])
        ->condition('id', $committed->id())->execute()->fetchField());
      $this->assertStringContainsString('Agency contact cache invalidation failed', file_get_contents($cleanupLog));
    }
    finally {
      $memory->setValue($storage, $originalMemory);
      if ($originalLog !== FALSE) {
        ini_set('error_log', $originalLog);
      }
      unlink($cleanupLog);
    }
    // Controlled client linkage preserves history and emits nothing on replay.
    $client = User::create(['name' => 'synthetic-client', 'status' => 1]);
    $client->save();
    $linkId = (int) $committed->id();
    $linkVid = (int) $committed->getRevisionId();
    $clientId = (int) $client->id();
    $this->refused(fn() => $unqualified->bindClient($linkId, $linkVid, $clientId, 'Link'), 'contact_binding_unqualified');
    $before = $this->counts();
    $policy->allowLink = FALSE;
    $this->refused(fn() => $writer->bindClient($linkId, $linkVid, $clientId, 'Link'), 'contact_binding_denied');
    $policy->allowLink = TRUE;
    $policy->failEvidence = TRUE;
    $this->refused(fn() => $writer->bindClient($linkId, $linkVid, $clientId, 'Link'), 'synthetic_evidence_failed');
    $policy->failEvidence = FALSE;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $writer->bindClient($linkId, $linkVid, $clientId, 'Link');
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $linked = $writer->bindClient($linkId, $linkVid, $clientId, 'Link');
    $this->assertSame($client->uuid(), $linked->get('client_user_uuid')->value);
    $priorContact = $storage->loadRevision($linkVid);
    $this->assertInstanceOf(CommercialContact::class, $priorContact);
    $this->assertTrue($priorContact->get('client_user')->isEmpty());
    $after = $this->counts();
    $replay = $writer->bindClient($linkId, (int) $linked->getRevisionId(), $clientId, 'Retry');
    $this->assertSame((int) $linked->getRevisionId(), (int) $replay->getRevisionId());
    $this->assertSame($after, $this->counts());
    $this->refused(fn() => $writer->bindClient($linkId, (int) $linked->getRevisionId(), (int) $this->operator->id(), 'Conflict'), 'contact_client_conflict');
    $policy->onLink = static function () use ($database, $clientId): void {
      $database->update('users_field_data')->fields(['status' => 0])->condition('uid', $clientId)->execute();
    };
    $this->refused(fn() => $writer->bindClient($linkId, (int) $linked->getRevisionId(), $clientId, 'Late blocked retry'), 'contact_client_identity_changed');
    $policy->onLink = NULL;
    $this->assertSame($after, $this->counts());
    $this->assertSame(1, (int) $database->select('users_field_data')->fields('users_field_data', ['status'])->condition('uid', $clientId)->execute()->fetchField());
    $this->operator->block()->save();
    $this->refused(fn() => $writer->create($values), 'contact_identity_unavailable');
  }

  /**
   * Counts persisted revisions, identity reservations and evidence together.
   */
  private function counts(): array {
    $database = $this->container->get('database');
    $counts = [];
    foreach (['agency_commercial_contact_revision', 'agency_migrate_identity_reservation', 'contact_command_evidence'] as $table) {
      $counts[] = (int) $database->select($table)->countQuery()->execute()->fetchField();
    }
    return $counts;
  }

  /**
   * Refusals remain observable through native storage exception wrappers.
   */
  private function refused(callable $operation, string $reason): void {
    try {
      $operation();
      $this->fail('An unqualified contact write succeeded.');
    }
    catch (\Throwable $error) {
      $this->assertStringContainsString($reason, $error->getMessage());
    }
  }

}
