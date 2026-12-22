<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial\ContactMigration\ContactPreflight;
use Drupal\agency_commercial\ContactMigration\ContactProjection;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\ContactRestorationGuardInterface;
use Drupal\agency_commercial_contacts\ContactProjectionGuardInterface;
use Drupal\agency_commercial_contacts\ContactLineageManifest;
use Drupal\agency_commercial_contacts\ContactRootRestorer;
use Drupal\agency_commercial_contacts\ContactRootProjection;
use Drupal\agency_commercial_contacts\SourceClaimGuardInterface;
use Drupal\agency_commercial_contacts\SourceClaimHistory;
use Drupal\agency_commercial_contacts\UnavailableContactRestorationGuard;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_commercial_contacts\OrganizationCommerceHistory;
use Drupal\agency_commercial_contacts\CommerceHistoryGuardInterface;
use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_commercial_contacts\ContactWriteGuardInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\agency_organization\Entity\Organization;
use Drupal\agency_organization\OrganizationWriteGuardInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Installed contact roots refuse unqualified writers and share source IDs.
 *
 * Failure cases: generic access, default writer, missing allocator, explicit
 * IDs, stale revisions, independent sequences and retained history deletion.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class NativeOrganizationStorageTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'address',
  ];

  /**
   * Cover reviewed single-column and two-column storage independently.
   */
  public static function phoneLayouts(): array {
    return ['original' => [FALSE], 'two columns' => [TRUE]];
  }

  /**
   * Exact source roots survive restoration, retries, evidence and rollback.
   */
  #[DataProvider('phoneLayouts')]
  public function testRestoreReviewedSourceRootHistory(bool $telephone2): void {
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', [
      'agency_organization_commerce',
      'agency_contact_source_claim',
      PhoneDerivation::TABLE,
    ]);
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/contact-source-history.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($fixture['source']['contacts'] as $index => &$contact) {
      if ($telephone2) {
        $contact['layout']['fields']['phone']['properties'] = ['e164' => 'string', 'value' => 'string'];
      }
      foreach ($contact['revisions'] as &$revision) {
        // Legacy current numbers and empty revisions keep distinct shapes.
        $phone = $revision['default'] ? [['value' => '+1 202 555 0101']] : [];
        if ($telephone2) {
          $phone = [[
            'e164' => $revision['default'] ? '+12025550101' : NULL,
            'value' => $revision['default'] ? '+1 202 555 0101' : ' +1 202 555 0100 ',
          ],
          ];
        }
        $revision['fields']['phone'][$revision['langcode']] = $phone;
      }
      unset($revision);
      $review = &$fixture['crosswalk'][$index];
      $review['watermark'] = ContactPreflight::watermark($contact, $fixture['source']['users']);
      $review['review_digest'] = ContactPreflight::reviewDigest($review);
      unset($review);
    }
    unset($contact);
    $projection = ContactPreflight::preflight($fixture['source'], $fixture['crosswalk'], [
      'person' => ['ids' => [], 'uuids' => [], 'revision_ids' => []],
      'organization' => ['ids' => [], 'uuids' => [], 'revision_ids' => []],
    ]);
    $database = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $tenant = '90000000-0000-4000-8000-000000000001';
    $scope = ['host' => $fixture['source']['host'], 'tenant' => $fixture['source']['tenant'], 'tenant_uuid' => $tenant];
    $guard = new class() implements ContactRestorationGuardInterface, ContactProjectionGuardInterface {

      /**
       * Synthetic required-evidence outage.
       */
      public bool $fail = FALSE;

      /**
       * Evidence calls, not a durable event counter.
       */
      public int $events = 0;

      /**
       * Returns callbacks observed through the restoration service.
       */
      public function eventCount(): int {
        return $this->events;
      }

      /**
       * Synthetic evidence callback mutation.
       */
      public ?\Closure $mutate = NULL;

      /**
       * Synthetic authorization callback mutation.
       */
      public ?\Closure $onAssert = NULL;

      /**
       * {@inheritdoc}
       */
      public function assertRestoring(array $root, string $tenantUuid): void {
        ($this->onAssert ?? static fn () => NULL)();
      }

      /**
       * {@inheritdoc}
       */
      public function assertReading(array $mapping, string $tenantUuid): void {
        ($this->onAssert ?? static fn () => NULL)();
      }

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $root, string $tenantUuid): void {
        if ($this->fail) {
          throw new \RuntimeException('synthetic_restoration_evidence_failed');
        }
        if ($this->mutate !== NULL) {
          ($this->mutate)();
        }
        $this->events++;
      }

    };
    $restorer = new ContactRootRestorer($database, $manager, $guard);
    $default = new ContactRootRestorer($database, $manager, new UnavailableContactRestorationGuard());
    $records = $projection->records();
    $root = reset($records);
    $transaction = $database->startTransaction();
    try {
      $default->restore($root, $tenant);
      $this->fail('Unqualified restoration must refuse.');
    }
    catch (\LogicException $error) {
      $this->assertSame('contact_restoration_unqualified', $error->getMessage());
    }
    $guard->fail = TRUE;
    try {
      $restorer->restore($root, $tenant);
      $this->fail('Missing evidence must refuse.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('synthetic_restoration_evidence_failed', $error->getMessage());
    }
    $this->assertSame(0, (int) $database->select('agency_commercial_contact')->countQuery()->execute()->fetchField());
    $guard->fail = FALSE;
    $guard->mutate = function () use ($database, $root): void {
      $row = $database->select('agency_commercial_contact_revision', 'r')->fields('r')
        ->condition('id', $root['id'])->range(0, 1)->execute()->fetchAssoc();
      $row['revision_id'] = 999;
      $database->insert('agency_commercial_contact_revision')->fields($row)->execute();
    };
    try {
      $restorer->restore($root, $tenant);
      $this->fail('Unexpected history from an evidence callback must refuse.');
    }
    catch (\LogicException $error) {
      $this->assertSame('contact_restoration_changed', $error->getMessage());
    }
    $this->assertSame(0, (int) $database->select('agency_commercial_contact_revision')->countQuery()->execute()->fetchField());
    $guard->mutate = NULL;
    $guard->events = 0;
    foreach ($projection->records() as $record) {
      $this->assertTrue($restorer->restore($record, $tenant));
      $this->assertFalse($restorer->restore($record, $tenant));
      $stored = $manager->getStorage($record['type'])->loadUnchanged($record['id']);
      $this->assertInstanceOf(ContentEntityInterface::class, $stored);
      $this->assertSame($record['uuid'], $stored->uuid());
      $this->assertSame($record['default_revision_id'], (int) $stored->getRevisionId());
      $snapshot = $this->container->get('agency_migrate.identity_writer')->captureHistory($stored);
      $this->assertSame(count($record['revisions'] ?? $record['commercial_extension']), $snapshot['revision_count']);
      foreach ($snapshot['revisions'] as $revision) {
        $source = ($record['revisions'] ?? $record['commercial_extension'])[$revision['revision_id']];
        $this->assertSame($source['default'], $revision['default']);
        if ($record['kind'] === 'person') {
          foreach ($source['fields'] as $name => $items) {
            // A SQL-loaded Telephone 2 field materializes both null columns.
            // The inverse projection below must still reconstruct no items.
            if ($name === 'phone' && !$telephone2) {
              $items = [['e164' => NULL, 'value' => $items[0]['value'] ?? NULL]];
            }
            $this->assertSame($items, $revision['fields'][$name][$revision['langcode']], $name);
          }
        }
        else {
          $this->assertSame([], $revision['fields']['legal_name'][$revision['langcode']]);
        }
      }
    }
    $this->assertSame(count($projection->records()), $guard->eventCount());
    // Reconstruct from current SQL, not from the already-loaded source fixture.
    $commerceGuard = new class() implements CommerceHistoryGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertRoot(string $uuid, int $revisionId, string $operation): void {}

      /**
       * {@inheritdoc}
       */
      public function assertCommerce(string $uuid, int $revisionId, string $operation): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(string $uuid, int $revisionId): void {}

    };
    $commerce = new OrganizationCommerceHistory($database, $commerceGuard);
    $reader = new ContactRootProjection($database, $manager, $guard, $commerce);
    $actualRoots = [];
    foreach ($projection->records() as $record) {
      if ($record['kind'] === 'organization') {
        $this->refused(fn () => $reader->read($record, $tenant), 'contact_projection_commerce_missing');
        foreach ($record['commercial_extension'] as $revision) {
          $commerce->append($record['uuid'], $revision);
        }
      }
      $actualRoots[$record['uuid']] = $reader->read($record, $tenant);
      $this->assertSame($record, $actualRoots[$record['uuid']], 'Stored roots and components reconstruct the independent source projection.');
      // A qualified adapter may supply history in nonascending VID order.
      $historyKey = $record['kind'] === 'person' ? 'revisions' : 'commercial_extension';
      $reviewed = $record;
      $reviewed[$historyKey] = array_reverse($record[$historyKey], TRUE);
      $manifest = ContactLineageManifest::create($scope, $reviewed);
      // Seed the existing lineage format, then discard the in-memory manifest.
      // This tests retained-map reads, not a qualified host population copier.
      $database->insert('agency_migrate_lineage')->fields([
        'run_id' => '90000000-0000-4000-8000-000000000011',
        'source_entity_type' => 'crm_contact',
        'source_id' => $record['id'],
        'source_uuid' => $record['uuid'],
        'source_revision_id' => $record['default_revision_id'],
        'target_entity_type' => $record['type'],
        'target_id' => $record['id'],
        'target_uuid' => $record['uuid'],
        'target_revision_id' => $record['default_revision_id'],
        'content_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
        'history_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
        'recorded' => 101,
      ])->execute();
      unset($manifest);
      $lineage = $this->container->get('agency_migrate.lineage');
      $manifest = $lineage->manifest($lineage->bySource('crm_contact', $record['id']));
      $this->assertIsArray($manifest);
      $historyKey = $record['kind'] === 'person' ? 'revisions' : 'commercial_extension';
      foreach ($manifest['contact_projection']['mapping'][$historyKey] as $revisionMap) {
        $this->assertSame(['revision_id', 'default', 'langcode', 'fields'], array_keys($revisionMap));
        foreach ($revisionMap['fields'] as $items) {
          $this->assertSame([], $items, 'No source field values are retained in the structural mapping.');
        }
      }
      $this->assertSame($reviewed, ContactLineageManifest::reconstruct($manifest, $scope, $reader));
      $this->refused(fn () => ContactLineageManifest::reconstruct($manifest, array_replace($scope, ['tenant' => 'other']), $reader), 'contact_lineage_mapping_invalid');
      $defaultReader = $this->container->get('agency_commercial_contacts.root_projection');
      $this->refused(fn () => ContactLineageManifest::reconstruct($manifest, $scope, $defaultReader), 'contact_projection_unqualified');
      // Current loads use the base row. Revision-only reconstruction must not
      // certify a different value from the one ordinary current readers see.
      $field = $record['kind'] === 'person' ? 'label' : 'display_name';
      foreach ([$record['type'], $record['type'] . '_revision'] as $table) {
        $drift = $database->startTransaction();
        $update = $database->update($table)->fields([$field => 'Changed current value'])->condition('id', $record['id']);
        if (str_ends_with($table, '_revision')) {
          $update->condition('revision_id', $record['default_revision_id']);
        }
        $update->execute();
        $this->refused(fn () => $reader->read($record, $tenant), 'contact_projection_current_changed');
        TransactionScope::rollBack($database, $drift);
        unset($drift);
        $this->assertSame($record, $reader->read($record, $tenant));
      }
      if ($record['kind'] === 'person' && !$telephone2) {
        // A number derived after transfer reverts to the recorded NULL only
        // when it matches the ledger. Any other value is history drift.
        $derived = $database->startTransaction();
        foreach (['agency_commercial_contact' => 'id', 'agency_commercial_contact_revision' => 'revision_id'] as $table => $key) {
          $database->update($table)->fields(['phone__e164' => '+12025550101'])
            ->condition($key, $key === 'id' ? $record['id'] : $record['default_revision_id'])->execute();
        }
        $this->refused(fn () => $reader->read($record, $tenant), 'contact_projection_history_changed');
        $database->insert(PhoneDerivation::TABLE)->fields([
          'revision_id' => $record['default_revision_id'],
          'id' => $record['id'],
          'e164' => '+12025550101',
          'derived' => 1,
        ])->execute();
        $this->assertSame($record, $reader->read($record, $tenant));
        $calls = 0;
        $guard->onAssert = function () use (&$calls, $database, $record): void {
          if (++$calls === 2) {
            $database->delete(PhoneDerivation::TABLE)
              ->condition('revision_id', $record['default_revision_id'])->execute();
          }
        };
        $this->refused(fn () => $reader->read($record, $tenant), 'contact_projection_changed');
        $guard->onAssert = NULL;
        $this->assertSame($record, $reader->read($record, $tenant));
        $database->update(PhoneDerivation::TABLE)->fields(['e164' => '+12025550199'])->execute();
        $this->refused(fn () => $reader->read($record, $tenant), 'contact_projection_history_changed');
        TransactionScope::rollBack($database, $derived);
        unset($derived);
      }
      $tamper = $database->startTransaction();
      if ($record['kind'] === 'person') {
        $database->update('agency_commercial_contact')->fields(['label' => 'Changed native value'])
          ->condition('id', $record['id'])->execute();
        $database->update('agency_commercial_contact_revision')->fields(['label' => 'Changed native value'])
          ->condition('revision_id', $record['default_revision_id'])->execute();
      }
      else {
        $database->update('agency_organization_commerce')->fields(['label_value' => 'Changed native value'])
          ->condition('revision_id', $record['default_revision_id'])->execute();
      }
      $read = $reader->read($record, $tenant);
      $historyKey = $record['kind'] === 'person' ? 'revisions' : 'commercial_extension';
      $this->assertSame('Changed native value', $read[$historyKey][$record['default_revision_id']]['fields']['label'][0]['value']);
      $this->assertNotSame($record, $read, 'Reconciliation cannot mask stored drift with cached source values.');
      $this->refused(fn () => ContactLineageManifest::reconstruct($manifest, $scope, $reader), 'contact_lineage_drift');
      TransactionScope::rollBack($database, $tamper);
      unset($tamper);
      $this->assertSame($record, $reader->read($record, $tenant));
      $this->refused(fn () => $reader->read($record, '90000000-0000-4000-8000-000000000099'), 'contact_projection_identity_changed');
      if ($record['kind'] === 'organization') {
        $calls = 0;
        $guard->onAssert = function () use (&$calls, $database, $record): void {
          if (++$calls === 2) {
            $database->update('agency_organization_commerce')->fields(['label_value' => 'Changed during read authorization'])
              ->condition('revision_id', $record['default_revision_id'])->execute();
          }
        };
        $this->refused(fn () => $reader->read($record, $tenant), 'contact_projection_changed');
        $guard->onAssert = NULL;
        $this->assertSame($record, $reader->read($record, $tenant), 'A refused read rolls back the callback mutation.');
      }

    }

    $claimGuard = new class() implements SourceClaimGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertAccess(array $scope, string $operation, ?array $claims): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $scope, int $inserted): void {}

    };
    $claims = new SourceClaimHistory($database, $claimGuard);
    $scope = ['host' => $fixture['source']['host'], 'tenant' => $fixture['source']['tenant'], 'tenant_uuid' => $tenant];
    $this->assertSame(count($fixture['source']['claims']), $claims->restore($scope, $fixture['source']['claims']));
    $actualProjection = new ContactProjection($scope['host'], $scope['tenant'], $actualRoots, $fixture['source']['users'], $claims->read($scope));
    $this->assertSame($fixture['source'], $actualProjection->inverse(), 'Native roots, components and stored claims reconstruct the independent source envelope with its reviewed user bindings.');
    $changed = $root;
    $vid = $changed['default_revision_id'];
    $changed['revisions'][$vid]['fields']['label'][0]['value'] = 'Changed source';
    try {
      $restorer->restore($changed, $tenant);
      $this->fail('A changed immutable retry must refuse.');
    }
    catch (\LogicException $error) {
      $this->assertSame('contact_restoration_conflict', $error->getMessage());
    }
    $transaction->rollBack();
    unset($transaction);
    $manager->getStorage('agency_commercial_contact')->resetCache();
    $this->assertSame(0, (int) $database->select('agency_commercial_contact')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('agency_organization_revision')->countQuery()->execute()->fetchField());
  }

  /**
   * Current and historical identities share the enrolled source namespace.
   */
  public function testQualifiedOrganizationStorageAndDefaultDenial(): void {
    $this->requireRowLockingDriver();
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('agency_organization');
    $record = $storage->create(['tenant_uuid' => '10000000-0000-4000-8000-000000000001']);
    $this->assertInstanceOf(Organization::class, $record);
    $this->refused(fn () => $record->save(), 'organization_writer_unqualified');
    $this->assertFalse($record->access('view', $this->operator));
    $this->assertFalse($record->access('update', $this->operator));
    $administrator = $manager->getStorage('user')->load(1);
    $this->assertInstanceOf(AccountInterface::class, $administrator);
    $this->assertFalse($record->access('view', $administrator));
    $this->assertFalse($manager->getAccessControlHandler('agency_organization')->createAccess(NULL, $administrator));
    $this->assertFalse($storage->getEntityType()->hasLinkTemplate('canonical'));
    $contacts = $manager->getStorage('agency_commercial_contact');
    $contact = $contacts->create(['tenant_uuid' => '10000000-0000-4000-8000-000000000001']);
    $this->refused(fn () => $contact->save(), 'contact_writer_unqualified');
    $this->assertFalse($contact->access('view', $administrator));
    $guard = new class() implements OrganizationWriteGuardInterface, ContactWriteGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertWriting(ContentEntityInterface $record): void {}

    };
    $this->container->set('agency_organization.write_guard', $guard);
    $this->container->set('agency_commercial_contacts.write_guard', $guard);
    $this->refused(fn () => $storage->save($storage->create(['tenant_uuid' => '10000000-0000-4000-8000-000000000001'])), 'allocation_authority_changed');
    $this->container->get('agency_migrate.authority')->register('crm', 'Synthetic organization qualification.');
    $database = $this->container->get('database');
    $database->update('agency_migrate_authority_state')->fields(['state' => 'agency', 'version' => 2])->condition('domain', 'crm')->execute();
    $allocator = new SharedIdentityAllocator($database, $this->container->get('agency_migrate.authority'), $this->container->get('agency_migrate.host_writer_fence'), [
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
    ]);
    $this->container->set('agency_migrate.shared_identity_allocator', $allocator);
    $manager->clearCachedDefinitions();
    $storage = $manager->getStorage('agency_organization');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $this->seedSources();
    $record = $storage->create(['tenant_uuid' => '10000000-0000-4000-8000-000000000001']);
    $record->save();
    $this->assertInstanceOf(Organization::class, $record);
    $this->assertNull($record->get('display_name')->value);
    $this->assertNull($record->get('legal_name')->value);
    $this->assertNull($record->get('kind')->value);
    $this->assertSame('private', $record->get('visibility')->value);
    $first = (int) $record->getRevisionId();
    $sourceMaximum = (int) $database->select('agency_migrate_legacy_item', 's')->fields('s', ['id'])->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchField();
    $this->assertGreaterThan($sourceMaximum, (int) $record->id());
    $contacts = $manager->getStorage('agency_commercial_contact');
    $contact = $contacts->create([
      'tenant_uuid' => '10000000-0000-4000-8000-000000000001',
      'label' => 'Private source label',
      'owner' => $this->operator->id(),
      'owner_uuid' => $this->operator->uuid(),
      'email' => 'PERSON@example.test',
      'email_original' => 'PERSON@example.test',
      'source' => 'manual',
    ]);
    $contact->save();
    $this->assertInstanceOf(CommercialContact::class, $contact);
    $this->assertGreaterThan((int) $record->id(), (int) $contact->id());
    $this->assertGreaterThan((int) $record->getRevisionId(), (int) $contact->getRevisionId());
    $this->assertNull($contact->get('person_uuid')->value);
    $this->assertTrue($contact->get('client_user')->isEmpty());
    $this->assertSame('PERSON@example.test', $contact->get('email')->value);
    $this->assertSame('Private source label', $contact->get('label')->value);
    $this->assertSame('Private source label', $contact->label());
    $this->assertSame([], $contacts->getQuery()->accessCheck(TRUE)->execute());
    $this->assertInstanceOf(RevisionableStorageInterface::class, $contacts);
    $contactRevision = (int) $contact->getRevisionId();
    $contact->set('label', 'Revised private label')->save();
    $this->assertSame('Private source label', $contacts->loadRevision($contactRevision)->get('label')->value);
    $this->commerceHistory($record);
    $stale = clone $record;
    $record->set('display_name', 'Reviewed alias')->save();
    $this->assertGreaterThan($first, (int) $record->getRevisionId());
    $this->assertNull($storage->loadRevision($first)->get('display_name')->value);
    $this->assertSame([], $storage->getQuery()->accessCheck(TRUE)->execute());
    $this->refused(fn () => $stale->save(), 'allocation_stale_revision');
    $this->refused(fn () => $storage->deleteRevision($first), 'allocation_retention_required');
    $this->refused(fn () => $storage->delete([$record]), 'allocation_retention_required');
    $this->refused(fn () => $storage->restore($record), 'allocation_restoration_required');
    $validator = $this->container->get('agency.recovery_uninstall_validator');
    $this->assertNotEmpty($validator->validate('agency_organization'));
    $database->delete('agency_organization')->execute();
    $this->assertNotEmpty($validator->validate('agency_organization'), 'Orphaned revision history must also prevent uninstall.');
    $database->delete('agency_organization_revision')->execute();
    $database->delete('agency_commercial_contact')->execute();
    $database->delete('agency_commercial_contact_revision')->execute();
    $this->assertNotEmpty($validator->validate('agency_commercial_contacts'), 'A commerce component alone must prevent removal.');
  }

  /**
   * Actual SQL retains typed private values and refuses either access veto.
   */
  private function commerceHistory(Organization &$record): void {
    $this->installSchema('agency_commercial_contacts', ['agency_organization_commerce']);
    $database = $this->container->get('database');
    $default = $this->container->get('agency_commercial_contacts.commerce_history');
    $uuid = $record->uuid();
    $vid = (int) $record->getRevisionId();
    $this->refused(fn () => $default->read($uuid, $vid), 'commerce_history_authority_unqualified');
    $guard = new class() implements CommerceHistoryGuardInterface {
      /**
       * Synthetic root veto.
       */
      public bool $denyRoot = FALSE;
      /**
       * Independent private-property veto.
       */
      public bool $denyCommerce = FALSE;
      /**
       * Synthetic transactional evidence failure.
       */
      public bool $failEvidence = FALSE;
      /**
       * Synthetic mutation during required evidence.
       */
      public ?\Closure $onEvidence = NULL;
      /**
       * Successful evidence append count.
       */
      public int $evidence = 0;
      /**
       * Private-property check count.
       */
      public int $commerceChecks = 0;
      /**
       * Check at which access is withdrawn.
       */
      public int $denyAfter = PHP_INT_MAX;

      /**
       * {@inheritdoc}
       */
      public function assertRoot(string $uuid, int $revisionId, string $operation): void {
        if ($this->denyRoot) {
          throw new \LogicException('synthetic_root_denied');
        }
      }

      /**
       * {@inheritdoc}
       */
      public function assertCommerce(string $uuid, int $revisionId, string $operation): void {
        if ($this->denyCommerce || ++$this->commerceChecks >= $this->denyAfter) {
          throw new \LogicException('synthetic_commerce_denied');
        }
      }

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(string $uuid, int $revisionId): void {
        if ($this->failEvidence) {
          throw new \LogicException('synthetic_evidence_failed');
        }
        ($this->onEvidence ?? static fn () => NULL)();
        $this->evidence++;
      }

    };
    $history = new OrganizationCommerceHistory($database, $guard);
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/organization-commerce-history.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $revision = $fixture['commercial_extension'][102];
    $revision['revision_id'] = $vid;
    $revision['default'] = TRUE;
    $this->refused(fn () => $history->append($uuid, $revision), 'commerce_history_caller_transaction_required');
    $transaction = $database->startTransaction();
    $history->append($uuid, $revision);
    $history->append($uuid, $revision);
    $this->assertSame(1, $guard->evidence, 'Exact retry adds no duplicate evidence.');
    $this->assertSame($revision, $history->read($uuid, $vid));
    $changed = $revision;
    $changed['fields']['email_original'][0]['value'] = 'changed@example.test';
    $this->refused(fn () => $history->append($uuid, $changed), 'commerce_history_immutable');
    $this->assertSame($revision, $history->read($uuid, $vid));
    TransactionScope::rollBack($database, $transaction);
    unset($transaction);
    $this->assertNull($history->read($uuid, $vid));
    $guard->failEvidence = TRUE;
    $transaction = $database->startTransaction();
    $this->refused(fn () => $history->append($uuid, $revision), 'synthetic_evidence_failed');
    $this->assertNull($history->read($uuid, $vid));
    TransactionScope::rollBack($database, $transaction);
    unset($transaction);
    $guard->failEvidence = FALSE;
    $guard->onEvidence = fn () => $database->update('agency_organization_commerce')
      ->fields(['label_value' => 'Changed during evidence'])->condition('organization_uuid', $uuid)->execute();
    $transaction = $database->startTransaction();
    $this->refused(fn () => $history->append($uuid, $revision), 'commerce_history_changed');
    $this->assertNull($history->read($uuid, $vid));
    TransactionScope::rollBack($database, $transaction);
    unset($transaction);
    $guard->onEvidence = NULL;
    $transaction = $database->startTransaction();
    $history->append($uuid, $revision);
    TransactionScope::commit($transaction);
    $this->assertSame($revision, $history->read($uuid, $vid));
    // A later root revision and its typed component share caller rollback.
    $transaction = $database->startTransaction();
    $record->set('legal_name', 'Synthetic next revision')->save();
    $later = $fixture['commercial_extension'][103];
    $later['revision_id'] = (int) $record->getRevisionId();
    $history->append($uuid, $later);
    $this->assertSame($later, $history->read($uuid, $later['revision_id']));
    $historical = $revision;
    $historical['default'] = FALSE;
    $this->assertSame($historical, $history->read($uuid, $vid));
    TransactionScope::rollBack($database, $transaction);
    unset($transaction);
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_organization');
    $storage->resetCache([$record->id()]);
    $reloaded = $storage->loadUnchanged($record->id());
    $this->assertInstanceOf(Organization::class, $reloaded);
    $record = $reloaded;
    $this->assertSame($vid, (int) $record->getRevisionId());
    $this->assertSame(1, (int) $database->select('agency_organization_commerce', 'c')->countQuery()->execute()->fetchField());
    $transaction = $database->startTransaction();
    $database->update('agency_organization_commerce')->fields(['address_present' => 2])->condition('organization_uuid', $uuid)->execute();
    $this->refused(fn () => $history->read($uuid, $vid), 'commerce_history_invalid');
    TransactionScope::rollBack($database, $transaction);
    unset($transaction);
    $guard->denyRoot = TRUE;
    $this->refused(fn () => $history->read($uuid, $vid), 'synthetic_root_denied');
    $guard->denyRoot = FALSE;
    $guard->denyCommerce = TRUE;
    $this->refused(fn () => $history->read($uuid, $vid), 'synthetic_commerce_denied');
    $guard->denyCommerce = FALSE;
    $guard->denyAfter = $guard->commerceChecks + 2;
    $this->refused(fn () => $history->read($uuid, $vid), 'synthetic_commerce_denied');
    $guard->denyAfter = PHP_INT_MAX;
    $this->refused(fn () => $history->read($uuid, $vid + 10000), 'commerce_history_root_missing');
    $this->assertNotEmpty($this->container->get('agency.recovery_uninstall_validator')->validate('agency_commercial_contacts'));
  }

  /**
   * A refusal must be observable and may not silently save a record.
   */
  private function refused(callable $operation, string $reason): void {
    try {
      $operation();
      $this->fail('An unqualified organization write succeeded.');
    }
    catch (EntityStorageException | \LogicException $error) {
      $this->assertStringContainsString($reason, $error->getMessage());
    }
  }

}
