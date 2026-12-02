<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_commercial_contacts\ContactWriteGuardInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\agency_organization\Entity\Organization;
use Drupal\agency_organization\OrganizationWriteGuardInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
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
    'telephone_validation', 'address',
  ];

  /**
   * Current and historical identities share the enrolled source namespace.
   */
  public function testQualifiedOrganizationStorageAndDefaultDenial(): void {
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
    $this->assertSame([], $contacts->getQuery()->accessCheck(TRUE)->execute());
    $this->assertInstanceOf(RevisionableStorageInterface::class, $contacts);
    $contactRevision = (int) $contact->getRevisionId();
    $contact->set('label', 'Revised private label')->save();
    $this->assertSame('Private source label', $contacts->loadRevision($contactRevision)->get('label')->value);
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
  }

  /**
   * A refusal must be observable and may not silently save a record.
   */
  private function refused(callable $operation, string $reason): void {
    try {
      $operation();
      $this->fail('An unqualified organization write succeeded.');
    }
    catch (EntityStorageException $error) {
      $this->assertStringContainsString($reason, $error->getMessage());
    }
  }

}
