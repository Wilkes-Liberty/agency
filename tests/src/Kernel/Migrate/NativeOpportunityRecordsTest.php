<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\OpportunityRecords;
use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\ContactRecords;
use Drupal\agency_commercial_contacts\OrganizationRecords;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\Core\Entity\ContentEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Native opportunity workflow with ordered references and atomic evidence.
 *
 * Failure cases precede implementation in docs/NATIVE_PIPELINE_WRITES.md.
 * Synthetic policies do not qualify a host's authority or deployed callers.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class NativeOpportunityRecordsTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'address',
  ];

  /**
   * Exercises native commands, references, history, denial and rollback.
   */
  public function testNativeOpportunityCommands(): void {
    $this->requireRowLockingDriver();
    $this->container->get('state')->set('agency_migrate_test.native_pipeline', TRUE);
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installEntitySchema('agency_opportunity');
    $this->installEntitySchema('agency_activity');
    $this->installSchema('agency_commercial_contacts', ['agency_organization_commerce']);
    $database = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $authority = $this->container->get('agency_migrate.authority');
    $authority->register('crm', 'Synthetic native opportunity qualification.');
    $database->update('agency_migrate_authority_state')->fields(['state' => 'agency', 'version' => 2])->condition('domain', 'crm')->execute();
    $spaces = [];
    foreach (['agency_opportunity' => 'crm_opportunities', 'agency_activity' => 'crm_activities'] as $type => $space) {
      $spaces[$space] = [
        'domain' => 'crm',
        'owners' => [$type],
        'id' => [$type => 'id'],
        'revision' => [$type . '_revision' => 'revision_id'],
      ];
    }
    $spaces['crm_contacts'] = [
      'domain' => 'crm',
      'owners' => ['organization', 'contact'],
      'id' => ['agency_organization' => 'id', 'agency_commercial_contact' => 'id'],
      'revision' => [
        'agency_organization_revision' => 'revision_id',
        'agency_commercial_contact_revision' => 'revision_id',
      ],
    ];
    $this->container->set('agency_migrate.shared_identity_allocator', new SharedIdentityAllocator(
      $database, $authority, $this->container->get('agency_migrate.host_writer_fence'), $spaces));
    $manager->clearCachedDefinitions();
    $database->schema()->createTable('pipeline_command_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'uuid' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $tenant = '10000000-0000-4000-8000-000000000001';
    $validation = new RecordValidation(['agency_commercial_contact' => 'contact'],
      static fn($owner): bool => $owner !== NULL && $owner->isActive(),
      static fn(): bool => FALSE, static function (): void {});
    $contacts = new ContactRecords($database, $manager, $this->container->get('current_user'), $tenant,
      $validation, static fn(): bool => TRUE, static function (): void {});
    $this->container->set('agency_commercial_contacts.write_guard', $contacts);
    $first = $contacts->create(['label' => 'First contact', 'owner' => $this->operator->id(), 'source' => 'referral']);
    $second = $contacts->create(['label' => 'Second contact', 'owner' => $this->operator->id(), 'source' => 'referral']);
    $tuple = static fn($contact): array => [
      'kind' => 'person',
      'target_id' => $contact->id(),
      'target_uuid' => $contact->uuid(),
    ];
    $organizations = new OrganizationRecords($database, $manager, $this->container->get('current_user'), $tenant,
      $validation, static fn(): bool => TRUE, static fn(): bool => TRUE, static function (): void {});
    $this->container->set('agency_organization.write_guard', $organizations);
    $organization = $organizations->create(['display_name' => 'Shareable organization'], [
      'label' => 'Private organization label',
      'owner' => $this->operator->id(),
      'source' => 'referral',
    ]);
    $organizationTuple = [
      'kind' => 'organization',
      'target_id' => $organization->id(),
      'target_uuid' => $organization->uuid(),
    ];
    $policy = (object) [
      'privateDeniedUuid' => NULL,
      'privateSeen' => NULL,
      'allowed' => TRUE,
      'privateAllowed' => TRUE,
      'rootAllowed' => TRUE,
      'onEvidence' => NULL,
      'onAuthorize' => NULL,
    ];
    $writer = new OpportunityRecords($database, $manager, $this->container->get('current_user'), $tenant,
      function (Opportunity $record, $actor, bool $agent) use ($policy): bool {
        if ($policy->onAuthorize !== NULL) {
          ($policy->onAuthorize)($record);
        }
        return $policy->allowed && !$agent && (int) $actor->id() === (int) $this->operator->id();
      },
      static function () use ($policy): bool {
        return $policy->rootAllowed;
      },
      static function ($root, $commerce) use ($policy): bool {
        if ($commerce !== NULL) {
          $policy->privateSeen = $commerce;
        }
        return $policy->privateAllowed && $root->uuid() !== $policy->privateDeniedUuid;
      },
      static fn($owner): bool => $owner->isActive(),
      static function (): void {},
      static function (Opportunity $record) use ($database, $policy): void {
        $database->insert('pipeline_command_evidence')->fields(['uuid' => $record->uuid()])->execute();
        if ($policy->onEvidence !== NULL) {
          ($policy->onEvidence)($record);
        }
      }, ['agency_migrate_legacy_item']);
    $values = [
      'title' => 'Synthetic opportunity',
      'owner_uid' => $this->operator->id(),
      'source' => 'referral',
      'next_action' => 'Review scope',
      'next_action_at' => '2027-01-02T09:00:00',
      'contact' => [$tuple($second), $organizationTuple, $tuple($first)],
      'external_keys' => ['EX-02', 'EX-01'],
    ];
    $storage = $manager->getStorage('agency_opportunity');
    $this->assertInstanceOf(SharedIdentityStorage::class, $storage);
    $this->refused(fn() => $writer->create($values), 'pipeline_writer_unqualified');
    $this->container->set('agency_commercial.pipeline_write_guard', $writer);
    $this->refused(fn() => $storage->create($values)->save(), 'pipeline_writer_unqualified');
    $this->refused(fn() => $writer->create($values + ['stage' => 'won']), 'pipeline_field_not_editable');
    $policy->allowed = FALSE;
    $this->refused(fn() => $writer->create($values), 'pipeline_access_denied');
    $policy->allowed = TRUE;
    $this->refused(fn() => $writer->create($values, TRUE), 'pipeline_access_denied');
    $policy->rootAllowed = FALSE;
    $this->refused(fn() => $writer->create($values), 'pipeline_root_reference_denied');
    $policy->rootAllowed = TRUE;
    $policy->privateAllowed = FALSE;
    $this->refused(fn() => $writer->create($values), 'pipeline_private_reference_denied');
    $policy->privateAllowed = TRUE;
    $policy->privateDeniedUuid = $organization->uuid();
    $this->refused(fn() => $writer->create($values), 'pipeline_private_reference_denied');
    $policy->privateDeniedUuid = NULL;
    $this->container->set('agency_migrate_test.opportunity_create', static function (ContentEntityInterface $record): void {
      $record->set('first_touch', 'Uncontrolled attribution');
    });
    $this->refused(fn() => $writer->create($values), 'pipeline_controlled_field_changed');
    $this->container->set('agency_migrate_test.opportunity_create', static function (): void {});
    $record = $writer->create($values);
    $id = (int) $record->id();
    $revision = (int) $record->getRevisionId();
    $this->assertIsArray($policy->privateSeen);
    $this->assertStringContainsString('Private organization label', json_encode($policy->privateSeen, JSON_THROW_ON_ERROR));
    $this->assertSame('inbound', $record->get('stage')->value);
    $this->assertTrue($record->get('amount')->isEmpty());
    $this->assertSame($this->operator->uuid(), $record->get('owner_uuid')->value);
    $this->assertSame($this->operator->uuid(), $record->get('revision_user_uuid')->value);
    $reloaded = $storage->loadUnchanged($id);
    $this->assertInstanceOf(Opportunity::class, $reloaded);
    $this->assertSame([$second->uuid(), $organization->uuid(), $first->uuid()], array_column($reloaded->get('contact')->getValue(), 'target_uuid'));
    $this->assertSame(['EX-02', 'EX-01'], array_column($reloaded->get('external_keys')->getValue(), 'value'));
    $provider = $manager->getStorage('agency_migrate_legacy_item')->create(['title' => 'Independent document']);
    $this->assertInstanceOf(ContentEntityInterface::class, $provider);
    $provider->save();
    $documentColumns = $storage->getTableMapping()->getColumnNames('document');
    $seed = [
      'amount' => '12.30',
      $documentColumns['target_type'] => 'agency_migrate_legacy_item',
      $documentColumns['target_id'] => $provider->id(),
      $documentColumns['target_uuid'] => $provider->uuid(),
      'document_revision' => $provider->getRevisionId(),
    ];
    foreach (['agency_opportunity', 'agency_opportunity_revision'] as $table) {
      $database->update($table)->fields($seed)
        ->condition('id', $id)->condition('revision_id', $revision)->execute();
    }
    $updated = $writer->update($id, $revision, ['title' => 'Corrected title', 'external_keys' => ['EX-03']]);
    $this->assertGreaterThan($revision, (int) $updated->getRevisionId());
    $reloaded = $storage->loadUnchanged($id);
    $this->assertInstanceOf(Opportunity::class, $reloaded);
    $this->assertSame('12.30', $reloaded->get('amount')->value);
    $historical = $storage->loadRevision($revision);
    $this->assertInstanceOf(Opportunity::class, $historical);
    $this->assertSame('Synthetic opportunity', $historical->get('title')->value);
    $this->assertSame(['EX-02', 'EX-01'], array_column($historical->get('external_keys')->getValue(), 'value'));
    $this->refused(fn() => $writer->update($id, $revision, ['title' => 'Stale']), 'This record changed');
    $this->refused(fn() => $updated->save(), 'pipeline_writer_unqualified');
    $this->refused(fn() => $writer->create(['next_action_at' => '2027-02-30T09:00:00'] + $values), 'date');
    $invalid = $values;
    $invalid['contact'][0]['target_uuid'] = $tenant;
    $this->refused(fn() => $writer->create($invalid), 'pipeline_reference_invalid');
    $linked = $writer->create(['previous_opportunity' => $id] + $values);
    $this->assertSame($record->uuid(), $linked->get('previous_opportunity_uuid')->value);
    $before = $this->counts();
    $policy->onEvidence = static function (): void {
      throw new \LogicException('synthetic_evidence_failed');
    };
    $this->refused(fn() => $writer->create($values), 'synthetic_evidence_failed');
    $policy->onEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $writer->update($id, (int) $updated->getRevisionId(), ['title' => 'Caller rolled back']);
    $outer->rollBack();
    unset($outer);
    $reloaded = $storage->loadUnchanged($id);
    $this->assertInstanceOf(Opportunity::class, $reloaded);
    $this->assertSame('Corrected title', $reloaded->get('title')->value);
    $this->assertSame($before, $this->counts());
    $policy->onAuthorize = static fn(Opportunity $record) => $record->set('stage', 'won');
    $this->refused(fn() => $writer->create($values), 'contact_callback_changed');
    $policy->onAuthorize = fn() => $writer->create($values);
    $this->refused(fn() => $writer->create($values), 'contact_writer_reentrant');
    $policy->onAuthorize = NULL;
    $this->container->set('agency_migrate_test.opportunity_presave', static function (ContentEntityInterface $record): void {
      $record->set('stage', 'won');
    });
    $this->refused(fn() => $writer->create($values), 'contact_storage_changed');
    $this->container->set('agency_migrate_test.opportunity_presave', static function (): void {});
    $policy->onEvidence = static function (Opportunity $record) use ($database): void {
      $database->update('agency_opportunity__external_keys')->fields(['external_keys_value' => 'CHANGED'])
        ->condition('entity_id', $record->id())->condition('delta', 0)->execute();
    };
    $this->refused(fn() => $writer->create($values), 'contact_storage_changed');
    $policy->onEvidence = static function () use ($database, $updated): void {
      $database->update('agency_opportunity_revision')->fields(['title' => 'Changed old history'])
        ->condition('revision_id', $updated->getRevisionId())->execute();
    };
    // The command preserves the selected predecessor, not all history.
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['title' => 'History mutation']), 'contact_storage_changed');
    $capture = (object) ['prior' => NULL];
    $policy->onAuthorize = static function (Opportunity $record) use ($capture, $updated): void {
      if ((int) $record->getRevisionId() === (int) $updated->getRevisionId()) {
        $capture->prior = $record;
      }
    };
    $policy->onEvidence = static function () use ($database, $capture): void {
      if (!$capture->prior instanceof Opportunity) {
        throw new \LogicException('synthetic_prior_not_captured');
      }
      $old = (int) $capture->prior->getRevisionId();
      foreach ([
        'agency_opportunity_revision', 'agency_opportunity_revision__contact',
        'agency_opportunity_revision__external_keys',
      ] as $table) {
        $rows = $database->select($table, 'r')->fields('r')->condition('revision_id', $old)->execute();
        while ($row = $rows->fetchAssoc()) {
          $row['revision_id'] = 999999;
          $database->insert($table)->fields($row)->execute();
        }
      }
      $database->update('agency_opportunity_revision')->fields(['title' => 'Changed actual predecessor'])->condition('revision_id', $old)->execute();
      $capture->prior->set('revision_id', 999999);
    };
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['title' => 'Redirected history']), 'pipeline_prior_history_changed');
    $policy->onAuthorize = NULL;
    $policy->onEvidence = static function () use ($database, $provider, $tenant): void {
      $database->update('agency_migrate_legacy_item')->fields(['uuid' => $tenant])
        ->condition('id', $provider->id())->execute();
    };
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['title' => 'Provider mutation']), 'pipeline_provider_identity_changed');
    $this->assertSame($provider->uuid(), $database->select('agency_migrate_legacy_item')->fields('agency_migrate_legacy_item', ['uuid'])
      ->condition('id', $provider->id())->execute()->fetchField());
    $policy->onEvidence = static function () use ($database, $provider): void {
      $database->update('agency_migrate_legacy_item_revision')->fields(['id' => 99999])
        ->condition('revision_id', $provider->getRevisionId())->execute();
    };
    $this->refused(fn() => $writer->update($id, (int) $updated->getRevisionId(), ['title' => 'Provider revision mutation']), 'pipeline_provider_identity_changed');
    $policy->onEvidence = static function () use ($database, $organization): void {
      $database->update('agency_organization_commerce')->fields(['label_value' => 'Changed private label'])
        ->condition('organization_uuid', $organization->uuid())->execute();
    };
    $this->refused(fn() => $writer->create($values), 'pipeline_reference_changed');
    $policy->onEvidence = NULL;
    $this->assertSame($before, $this->counts());
  }

  /**
   * Counts revisions, shared reservations and required evidence together.
   */
  private function counts(): array {
    $database = $this->container->get('database');
    $counts = [];
    foreach (['agency_opportunity_revision', 'agency_migrate_identity_reservation', 'pipeline_command_evidence'] as $table) {
      $counts[] = (int) $database->select($table)->countQuery()->execute()->fetchField();
    }
    return $counts;
  }

  /**
   * Keeps native storage wrappers while requiring the concrete refusal.
   */
  private function refused(callable $operation, string $reason): void {
    try {
      $operation();
    }
    catch (\Throwable $error) {
      $this->assertStringContainsString($reason, $error->getMessage());
      return;
    }
    $this->fail('An unqualified pipeline write succeeded.');
  }

}
