<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\CommerceRevision;
use Drupal\agency_commercial_contacts\NativeContactLookup;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_commercial_contacts\OrganizationCommerceHistory;
use Drupal\agency_commercial_contacts\OrganizationRecords;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_organization\Entity\Organization;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Database\Database;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * One native organization and private commerce revision share a transaction.
 *
 * Failure cases precede this case in docs/ORGANIZATION_CONTACT_WRITES.md.
 * Policy and writer exclusion are synthetic, not host acceptance.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class OrganizationContactRecordsTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'address',
  ];

  /**
   * Native create/edit, separate policy, retained history and atomic rollback.
   */
  public function testOrganizationCommands(): void {
    $this->requireRowLockingDriver();
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', ['agency_organization_commerce']);
    $database = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $authority = $this->container->get('agency_migrate.authority');
    $authority->register('crm', 'Synthetic organization command qualification.');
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
    $policy = (object) [
      'root' => TRUE,
      'commerce' => TRUE,
      'fail' => FALSE,
      'evidence' => NULL,
      'authorize' => NULL,
      'link' => TRUE,
      'onLink' => NULL,
      'merge' => FALSE,
    ];
    $validation = new RecordValidation(['agency_commercial_contact' => 'contact'],
      static fn($owner): bool => $owner !== NULL && $owner->isActive(),
      static fn(): bool => FALSE, static function (): void {});
    $writer = new OrganizationRecords($database, $manager, $this->container->get('current_user'), $tenant, $validation,
      static fn(): bool => $policy->root,
      static function (CommercialContact $contact, $actor, bool $agent) use ($policy): bool {
        if ($policy->authorize !== NULL) {
          ($policy->authorize)($contact);
        }
        return $policy->commerce && !$agent;
      },
      static function (Organization $root, CommercialContact $contact) use ($database, $policy): void {
        $database->insert('contact_command_evidence')->fields(['uuid' => $root->uuid()])->execute();
        if ($policy->evidence !== NULL) {
          ($policy->evidence)($root, $contact);
        }
        if ($policy->fail) {
          throw new \LogicException('synthetic_evidence_failed');
        }
      }, static function () use ($policy): bool {
        if ($policy->onLink !== NULL) {
          ($policy->onLink)();
        }
        return $policy->link;
      }, static fn($client): bool => $client->isActive(), static fn(): bool => $policy->merge);
    $values = [
      'label' => 'Private supplier label',
      'owner' => $this->operator->id(),
      'email' => 'Sales@Example.test',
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
    $this->refused(fn() => $writer->create([], $values), 'organization_writer_unqualified');
    $this->container->set('agency_organization.write_guard', $writer);
    $storage = $manager->getStorage('agency_organization');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $this->refused(fn() => $storage->create(['tenant_uuid' => $tenant])->save(), 'organization_writer_unqualified');
    $this->refused(fn() => $writer->create(['tenant_uuid' => $tenant], $values), 'organization_field_not_editable');
    $this->refused(fn() => $writer->create([], $values + ['client_user' => $this->operator->id()]), 'organization_field_not_editable');
    $policy->root = FALSE;
    $this->refused(fn() => $writer->create([], $values), 'organization_access_denied');
    $policy->root = TRUE;
    $policy->commerce = FALSE;
    $this->refused(fn() => $writer->create([], $values), 'Commercial write is not permitted');
    $policy->commerce = TRUE;
    $this->refused(fn() => $writer->create([], $values, TRUE), 'Commercial write is not permitted');
    $this->assertSame([0, 0, 0, 0, 0, 0], $this->counts());
    // A private component has no entity save to derive the normalized phone.
    $root = $writer->create([], $values + ['phone' => '+12025550101']);
    $id = (int) $root->id();
    $vid = (int) $root->getRevisionId();
    $this->assertSame([['e164' => '+12025550101', 'value' => '+12025550101']], $this->component($root->uuid(), $vid)['fields']['phone']);
    $lookup = new NativeContactLookup($database, $tenant, static function () use ($authority, $database): void {
      if (($authority->lockOperationAuthority($database, 'crm')['state'] ?? NULL) !== 'agency') {
        throw new \LogicException('synthetic_authority_denied');
      }
    });
    $match = $lookup->lookup('SALES@example.test');
    $this->assertSame($id, $match['contact_id']);
    $this->assertSame('organization', $match['contact_kind']);
    $this->assertSame($root->uuid(), $match['contact_uuid']);
    $this->assertTrue($match['role']);
    $this->assertFalse($match['allow_opportunity']);
    $this->assertFalse($match['contact_allowed']);
    $commerceRow = $database->select('agency_organization_commerce', 'c')->fields('c')->condition('revision_id', $vid)->execute()->fetchAssoc();
    $database->delete('agency_organization_commerce')->condition('revision_id', $vid)->execute();
    $this->refused(fn() => $lookup->lookup('sales@example.test'), 'contact_commerce_unavailable');
    $database->insert('agency_organization_commerce')->fields($commerceRow)->execute();
    if ($database->driver() === 'mysql') {
      Database::addConnectionInfo('commerce_snapshot_other', 'default', $database->getConnectionOptions());
      $other = Database::getConnection('default', 'commerce_snapshot_other');
      $snapshot = $database->startTransaction();
      try {
        $database->select('agency_organization_commerce', 'c')->fields('c')->execute()->fetchAll();
        $other->delete('agency_organization_commerce')->condition('revision_id', $vid)->execute();
        $this->refused(fn() => $lookup->lookup('sales@example.test'), 'contact_commerce_unavailable');
      }
      finally {
        $snapshot->rollBack();
        unset($snapshot);
        $other->insert('agency_organization_commerce')->fields($commerceRow)->execute();
        Database::removeConnection('commerce_snapshot_other');
      }
    }
    $database->update('agency_organization_commerce')->fields(['contact_restriction_value' => 'do_not_contact'])->condition('revision_id', $vid)->execute();
    $this->assertTrue($lookup->lookup('sales@example.test')['do_not_contact']);
    $database->update('agency_organization_commerce')->fields(['contact_restriction_value' => 'unspecified'])->condition('revision_id', $vid)->execute();
    $database->update('agency_organization')->fields(['tenant_uuid' => '20000000-0000-4000-8000-000000000002'])->condition('id', $id)->execute();
    $this->assertNull($lookup->lookup('sales@example.test'));
    $database->update('agency_organization')->fields(['tenant_uuid' => $tenant])->condition('id', $id)->execute();
    $this->assertTrue($root->get('display_name')->isEmpty());
    $this->assertTrue($root->get('legal_name')->isEmpty());
    // Imported inactive clients remain bound without granting profile access.
    $client = User::create(['name' => 'private-inactive-client', 'status' => 0]);
    $client->save();
    $this->assertFalse($client->access('view', $this->operator));
    // Imported history can have a language and no derived phone. Resubmitting
    // the same number must preserve that NULL even with a caller-supplied key.
    $database->update('agency_organization_commerce')->fields([
      'phone_e164' => NULL,
      'langcode' => 'es',
      'client_user_id' => $client->id(),
      'client_user_uuid' => $client->uuid(),
    ])
      ->condition('organization_uuid', $root->uuid())->execute();
    $private = $this->component($root->uuid(), $vid);
    $this->assertSame([['e164' => NULL, 'value' => '+12025550101']], $private['fields']['phone']);
    $this->assertSame('Private supplier label', $private['fields']['label'][0]['value']);
    $this->assertSame('sales@example.test', $private['fields']['email'][0]['value']);
    $this->assertSame('Sales@Example.test', $private['fields']['email_original'][0]['value']);
    $this->assertSame(['id' => (int) $this->operator->id(), 'uuid' => $this->operator->uuid()], $private['owner']);
    $this->assertSame($private['owner'], $private['revision_user']);
    $this->assertSame(0, (int) $database->select('agency_commercial_contact')->countQuery()->execute()->fetchField());
    $this->refused(fn() => (new OrganizationCommerceHistory($database, $writer))->append($root->uuid(), $private), 'commerce_history_caller_transaction_required');
    $updated = $writer->update($id, $vid, ['display_name' => 'Approved shareable name'], [
      'label' => 'Revised private label',
      'phone' => ['value' => '+12025550101', 'e164' => '+12025550199'],
    ], FALSE, 'Reviewed correction');
    $newVid = (int) $updated->getRevisionId();
    $this->assertGreaterThan($vid, $newVid);
    $this->assertSame($root->uuid(), $updated->uuid());
    $this->assertSame('Approved shareable name', $updated->get('display_name')->value);
    $this->assertSame($private, $this->component($root->uuid(), $vid));
    $this->assertSame($private['fields']['phone'], $this->component($root->uuid(), $newVid)['fields']['phone']);
    $this->assertSame($private['fields']['address'], $this->component($root->uuid(), $newVid)['fields']['address']);
    $this->assertSame('Revised private label', $this->component($root->uuid(), $newVid)['fields']['label'][0]['value']);
    $this->assertSame('es', $this->component($root->uuid(), $newVid)['langcode']);
    $priorRoot = $storage->loadRevision($vid);
    $this->assertInstanceOf(Organization::class, $priorRoot);
    $this->assertTrue($priorRoot->get('display_name')->isEmpty());
    $this->refused(fn() => $writer->update($id, $vid, [], []), 'This record changed');
    $this->refused(fn() => $updated->save(), 'organization_writer_unqualified');
    $before = $this->counts();
    $policy->fail = TRUE;
    $this->refused(fn() => $writer->update($id, $newVid, [], ['label' => 'Uncommitted']), 'synthetic_evidence_failed');
    $policy->fail = FALSE;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $writer->update($id, $newVid, ['display_name' => 'Rolled back'], ['email' => 'Other@example.test']);
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $currentRoot = $storage->loadUnchanged($id);
    $this->assertInstanceOf(Organization::class, $currentRoot);
    $this->assertSame('Approved shareable name', $currentRoot->get('display_name')->value);
    $policy->authorize = fn() => $writer->create([], $values);
    $this->refused(fn() => $writer->create([], $values), 'contact_writer_reentrant');
    $policy->authorize = NULL;
    $policy->evidence = static fn(Organization $record) => $record->set('display_name', 'Unapproved mutation');
    $this->refused(fn() => $writer->create([], $values), 'contact_callback_changed');
    $policy->evidence = static function (Organization $record) use ($database): void {
      $database->update('agency_organization_commerce')->fields(['label_value' => 'Unapproved SQL mutation'])
        ->condition('organization_uuid', $record->uuid())->execute();
    };
    $this->refused(fn() => $writer->create([], $values), 'commerce_history_changed');
    $policy->evidence = static function () use ($database, $root, $newVid): void {
      $database->update('agency_organization_commerce')->fields(['label_value' => 'Changed prior history'])
        ->condition('organization_uuid', $root->uuid())->condition('revision_id', $newVid)->execute();
    };
    // Editing the selected revision must not modify its original component.
    $this->refused(fn() => $writer->update($id, $newVid, [], ['label' => 'Rollback prior mutation']), 'commerce_history_changed');
    $policy->evidence = static function () use ($database, $newVid): void {
      $database->update('agency_organization_revision')->fields(['display_name' => 'Corrupted prior root'])
        ->condition('revision_id', $newVid)->execute();
    };
    $this->refused(fn() => $writer->update($id, $newVid, [], ['label' => 'Rollback root history']), 'commerce_history_changed');
    $policy->evidence = static function () use ($database, $client): void {
      $database->update('users')->fields(['uuid' => '30000000-0000-4000-8000-000000000003'])
        ->condition('uid', $client->id())->execute();
    };
    $this->refused(fn() => $writer->update($id, $newVid, [], ['label' => 'Changed client UUID']), 'contact_client_identity_changed');
    $policy->evidence = NULL;
    $this->container->set('agency_migrate_test.organization_presave', static fn(Organization $record) => $record->set('display_name', '0123'));
    $this->refused(fn() => $writer->create(['display_name' => '123'], $values), 'contact_storage_changed');
    $this->container->set('agency_migrate_test.organization_presave', static function (): void {});
    $this->container->set('agency_migrate_test.organization_insert', static function (Organization $record) use ($database): void {
      foreach (['agency_organization', 'agency_organization_revision'] as $table) {
        $database->update($table)->fields(['display_name' => 'Changed SQL'])->condition('id', $record->id())->execute();
      }
    });
    $this->refused(fn() => $writer->create([], $values), 'contact_storage_changed');
    $this->container->set('agency_migrate_test.organization_insert', static function (): void {});
    $this->assertSame($before, $this->counts());
    $selected = $this->component($root->uuid(), $newVid);
    $database->delete('agency_organization_commerce')->condition('organization_uuid', $root->uuid())->condition('revision_id', $newVid)->execute();
    $this->refused(fn() => $writer->update($id, $newVid, [], []), 'organization_commerce_missing');
    $database->insert('agency_organization_commerce')->fields(CommerceRevision::encode($root->uuid(), $selected))->execute();
    $database->update('agency_organization_commerce')->fields(['merged_into_kind' => 'organization'])
      ->condition('organization_uuid', $root->uuid())->condition('revision_id', $newVid)->execute();
    $this->refused(fn() => $writer->update($id, $newVid, [], []), 'commerce_binding_invalid');
    $database->update('agency_organization_commerce')->fields([
      'merged_into_id' => $id,
      'merged_into_uuid' => $root->uuid(),
      'merged_into_kind' => 'organization',
    ])
      ->condition('organization_uuid', $root->uuid())->condition('revision_id', $newVid)->execute();
    $this->refused(fn() => $writer->update($id, $newVid, [], []), 'Merged contacts are tombstones');
    // A new client link belongs only to private commerce and is replay-safe.
    $client->activate()->save();
    $linkRoot = $writer->create(['display_name' => 'Shareable company'], $values + ['phone' => '+12025550118']);
    $linkId = (int) $linkRoot->id();
    $linkVid = (int) $linkRoot->getRevisionId();
    $clientId = (int) $client->id();
    $originalComponent = $this->component($linkRoot->uuid(), $linkVid);
    $unqualified = new OrganizationRecords($database, $manager, $this->container->get('current_user'), $tenant, $validation,
      static fn(): bool => TRUE, static fn(): bool => TRUE, static function (): void {});
    $this->refused(fn() => $unqualified->bindClient($linkId, $linkVid, $clientId, 'Link'), 'contact_binding_unqualified');
    $before = $this->counts();
    $policy->link = FALSE;
    $this->refused(fn() => $writer->bindClient($linkId, $linkVid, $clientId, 'Link'), 'contact_binding_denied');
    $policy->link = TRUE;
    $policy->fail = TRUE;
    $this->refused(fn() => $writer->bindClient($linkId, $linkVid, $clientId, 'Link'), 'synthetic_evidence_failed');
    $policy->fail = FALSE;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $writer->bindClient($linkId, $linkVid, $clientId, 'Link');
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $linked = $writer->bindClient($linkId, $linkVid, $clientId, 'Link');
    $this->assertSame(['id' => $clientId, 'uuid' => $client->uuid()], $this->component($linked->uuid(), (int) $linked->getRevisionId())['client_user']);
    $this->assertSame($originalComponent, $this->component($linkRoot->uuid(), $linkVid));
    $this->assertSame('Shareable company', $linked->get('display_name')->value);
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
    $retiring = $writer->create(['display_name' => 'Retained Organization'], $values);
    $retiringId = (int) $retiring->id();
    $retiringVid = (int) $retiring->getRevisionId();
    $beforeRetirement = $this->component($retiring->uuid(), $retiringVid);
    $survivor = ['kind' => 'organization', 'id' => $linkId, 'uuid' => $linked->uuid()];
    $token = str_repeat('a', 64);
    $this->refused(fn() => $unqualified->retireForMerge($retiringId, $retiringVid, $survivor, $token), 'contact_merge_unqualified');
    $before = $this->counts();
    $this->refused(fn() => $writer->retireForMerge($retiringId, $retiringVid, $survivor, $token), 'Commercial write is not permitted');
    $this->assertSame($before, $this->counts());
    $policy->merge = TRUE;
    $policy->fail = TRUE;
    $this->refused(fn() => $writer->retireForMerge($retiringId, $retiringVid, $survivor, $token), 'synthetic_evidence_failed');
    $policy->fail = FALSE;
    $this->assertSame($before, $this->counts());
    $retired = $writer->retireForMerge($retiringId, $retiringVid, $survivor, $token);
    $component = $this->component($retired->uuid(), (int) $retired->getRevisionId());
    $this->assertSame(['kind' => 'organization', 'uuid' => $linked->uuid(), 'id' => $linkId], $component['merged_into']);
    $this->assertSame($token, $component['fields']['merge_token'][0]['value']);
    $this->assertSame($beforeRetirement, $this->component($retired->uuid(), $retiringVid));
    $this->assertSame('Retained Organization', $retired->get('display_name')->value);
    // Changed input uses the configured region and ignores a forged E.164.
    $changed = $writer->update($linkId, (int) $linked->getRevisionId(), [], [
      'phone' => ['value' => '(202) 555-0143', 'e164' => '+12025550199'],
    ]);
    $this->assertSame([['e164' => '+12025550143', 'value' => '(202) 555-0143']], $this->component($changed->uuid(), (int) $changed->getRevisionId())['fields']['phone']);
    $this->assertSame($originalComponent['fields']['phone'], $this->component($linked->uuid(), (int) $linked->getRevisionId())['fields']['phone']);
    $this->operator->block()->save();
    $this->refused(fn() => $writer->create([], $values), 'contact_identity_unavailable');
  }

  /**
   * Reads typed component history without calling the command policy.
   */
  private function component(string $uuid, int $vid): array {
    $row = $this->container->get('database')->select('agency_organization_commerce', 'c')->fields('c')
      ->condition('organization_uuid', $uuid)->condition('revision_id', $vid)->execute()->fetchAssoc();
    $this->assertIsArray($row);
    return CommerceRevision::decode($row, TRUE);
  }

  /**
   * Counts both roots, revisions, reservations and evidence together.
   */
  private function counts(): array {
    $database = $this->container->get('database');
    $counts = [];
    foreach ([
      'agency_organization', 'agency_organization_revision',
      'agency_organization_commerce', 'agency_commercial_contact',
      'agency_migrate_identity_reservation', 'contact_command_evidence',
    ] as $table) {
      $counts[] = (int) $database->select($table)->countQuery()->execute()->fetchField();
    }
    return $counts;
  }

  /**
   * Refusals remain observable through storage wrappers.
   */
  private function refused(callable $operation, string $reason): void {
    try {
      $operation();
      $this->fail('An unqualified organization write succeeded.');
    }
    catch (\Throwable $error) {
      $this->assertStringContainsString($reason, $error->getMessage());
    }
  }

}
