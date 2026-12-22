<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial\ActivityRecords;
use Drupal\agency_commercial\ConversionPreparation;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\OpportunityRecords;
use Drupal\agency_commercial\PipelineWriteGuards;
use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\ContactRecords;
use Drupal\agency_commercial_contacts\OrganizationRecords;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Mixed native contact conversion uses existing signed-document/account ports.
 *
 * Failure cases precede implementation in docs/NATIVE_CONVERSION_WRITES.md.
 * Synthetic current policies do not qualify a host authority transition.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class NativeConversionRecordsTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'address', 'datetime', 'file', 'entity_test', 'agency_conversion_test',
    'agency_billing_evidence_test',
  ];

  /**
   * Qualifies mixed conversion, signed access, exact retry and rollback.
   */
  public function testNativeConversion(): void {
    $this->requireRowLockingDriver();
    $database = $this->container->get('database');
    if ($database->driver() === 'mysql') {
      $database->query('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    }
    $this->container->get('state')->set('agency_migrate_test.native_pipeline', TRUE);
    $manager = $this->container->get('entity_type.manager');
    $manager->clearCachedDefinitions();
    foreach ([
      'agency_organization', 'agency_commercial_contact', 'agency_opportunity',
      'agency_activity', 'entity_test_rev', 'file',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('agency_commercial_contacts', ['agency_organization_commerce']);
    $this->installSchema('agency_commercial', ['agency_activity_request']);
    $this->installConfig(['file']);
    $authority = $this->container->get('agency_migrate.authority');
    $authority->register('crm', 'Synthetic native conversion qualification.');
    $database->update('agency_migrate_authority_state')->fields(['state' => 'agency', 'version' => 2])->condition('domain', 'crm')->execute();
    $spaces = [
      'crm_contacts' => [
        'domain' => 'crm',
        'owners' => ['organization', 'contact'],
        'id' => ['agency_organization' => 'id', 'agency_commercial_contact' => 'id'],
        'revision' => [
          'agency_organization_revision' => 'revision_id',
          'agency_commercial_contact_revision' => 'revision_id',
        ],
      ],
    ];
    foreach (['agency_opportunity' => 'crm_opportunities', 'agency_activity' => 'crm_activities'] as $type => $space) {
      $spaces[$space] = [
        'domain' => 'crm',
        'owners' => [$type],
        'id' => [$type => 'id'],
        'revision' => [$type . '_revision' => 'revision_id'],
      ];
    }
    $this->container->set('agency_migrate.shared_identity_allocator', new SharedIdentityAllocator(
      $database, $authority, $this->container->get('agency_migrate.host_writer_fence'), $spaces));
    $manager->clearCachedDefinitions();
    $database->schema()->createTable('conversion_issues', [
      'fields' => [
        'profile_id' => ['type' => 'int', 'not null' => TRUE],
        'request_key' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
      ],
      'primary key' => ['profile_id'],
    ]);
    $database->schema()->createTable('conversion_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'uuid' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $tenant = '10000000-0000-4000-8000-000000000001';
    $account = $this->container->get('current_user');
    $allow = static fn(): bool => TRUE;
    $nothing = static function (): void {};
    $policy = (object) [
      'convert' => TRUE,
      'reachable' => TRUE,
      'evidence' => NULL,
      'onReachable' => NULL,
      'onIdentity' => NULL,
      'onIssue' => NULL,
    ];
    $evidence = static function ($record) use ($database): void {
      $database->insert('conversion_evidence')->fields(['uuid' => $record->uuid()])->execute();
    };
    $validation = new RecordValidation(['agency_commercial_contact' => 'contact'],
      static fn($owner): bool => $owner !== NULL && $owner->isActive(), static fn(): bool => FALSE, $nothing);
    $contacts = new ContactRecords($database, $manager, $account, $tenant, $validation, $allow, $evidence, $allow, $allow);
    $organizations = new OrganizationRecords($database, $manager, $account, $tenant, $validation, $allow, $allow, $evidence, $allow, $allow);
    $this->container->set('agency_commercial_contacts.write_guard', $contacts);
    $this->container->set('agency_organization.write_guard', $organizations);
    $values = ['owner' => $this->operator->id(), 'source' => 'referral'];
    $person = $contacts->create(['label' => 'Person contact', 'email' => 'person@example.test'] + $values);
    $organization = $organizations->create(['display_name' => 'Company'], [
      'label' => 'Private company',
      'email' => 'company@example.test',
    ] + $values);
    $client = $this->author;
    $profile = EntityTestRev::create(['type' => 'client', 'user_id' => $client->id()]);
    $profile->save();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private');
    $this->container->get('stream_wrapper_manager')->registerWrapper('private', PrivateStream::class, StreamWrapperInterface::LOCAL_NORMAL);
    file_put_contents('private://signed.txt', 'Synthetic executed agreement');
    $file = File::create(['uri' => 'private://signed.txt', 'status' => 1]);
    $file->save();
    $document = EntityTestRev::create([
      'type' => 'agreement',
      'published' => 1,
      'document_kind' => 'sow',
      'conversion_files' => $file->id(),
    ]);
    $document->save();
    $issuanceProof = static function (int $profileId) use ($database): \Closure {
      $request = $database->select('conversion_issues', 'i')->fields('i', ['request_key'])
        ->condition('profile_id', $profileId)->execute()->fetchField();
      if (!is_string($request)) {
        throw new \LogicException('synthetic_issuance_missing');
      }
      return static function () use ($database, $profileId, $request): void {
        $actual = $database->select('conversion_issues', 'i')->fields('i', ['request_key'])
          ->condition('profile_id', $profileId)->execute()->fetchField();
        if ($actual !== $request) {
          throw new \LogicException('synthetic_issuance_changed');
        }
      };
    };
    $preparation = new ConversionPreparation($database, $manager, [
      'identity_type' => 'user',
      'profile_type' => 'entity_test_rev',
      'profile_bundle' => 'client',
      'profile_owner_field' => 'user_id',
      'document_type' => 'entity_test_rev',
      'document_bundle' => 'agreement',
      'document_published_field' => 'published',
      'document_kind_field' => 'document_kind',
      'document_file_field' => 'conversion_files',
    ], static function ($identity) use ($policy): bool {
      if ($policy->onIdentity !== NULL) {
        ($policy->onIdentity)();
      }
      // Client login activation is independent of commercial eligibility.
      return (int) $identity->id() > 0;
    },
      static fn(): array => [['target_id' => $document->id(), 'target_revision_id' => $document->getRevisionId()]],
      static function () use ($policy): bool {
        if ($policy->onReachable !== NULL) {
          ($policy->onReachable)();
        }
        return $policy->reachable;
      },
      static function (int $id, string $request) use ($database, $issuanceProof, $policy): \Closure {
        if ($policy->onIssue !== NULL) {
          ($policy->onIssue)();
        }
        $database->insert('conversion_issues')->fields(['profile_id' => $id, 'request_key' => $request])->execute();
        return $issuanceProof($id);
      }, $issuanceProof);
    $activities = new ActivityRecords($database, $manager, $account, $tenant, $allow, $allow, $nothing, $nothing);
    $writer = new OpportunityRecords($database, $manager, $account, $tenant, $allow, $allow, $allow, $allow, $nothing,
      static function (Opportunity $record) use ($evidence, $policy): void {
        $evidence($record);
        if ($policy->evidence !== NULL) {
          ($policy->evidence)($record);
        }
      }, ['entity_test_rev'], $activities, $allow, $preparation, $contacts, $organizations, static fn(): bool => $policy->convert);
    $this->container->set('agency_commercial.pipeline_write_guard', new PipelineWriteGuards($writer, $activities));
    $opportunity = $writer->create([
      'title' => 'Mixed contact conversion',
      'owner_uid' => $this->operator->id(),
      'source' => 'referral',
      'next_action' => 'Review SOW',
      'next_action_at' => '2030-01-01T12:00:00',
      'contact' => [
        ['kind' => 'person', 'target_id' => $person->id(), 'target_uuid' => $person->uuid()],
        ['kind' => 'organization', 'target_id' => $organization->id(), 'target_uuid' => $organization->uuid()],
        ['kind' => 'person', 'target_id' => $person->id(), 'target_uuid' => $person->uuid()],
      ],
    ]);
    $id = (int) $opportunity->id();
    $clientId = (int) $client->id();
    $documentId = (int) $document->id();
    $this->refused(fn() => $writer->convert($id, (int) $opportunity->getRevisionId(), $clientId, $documentId, 'original-request'), 'complete the SOW');
    foreach (['qualified', 'discovery', 'proposal', 'negotiation', 'sow'] as $stage) {
      $opportunity = $writer->move($id, (int) $opportunity->getRevisionId(), $stage, 'Confirmed stage');
    }
    $revision = (int) $opportunity->getRevisionId();
    // Explicit provider eligibility permits a pending client without login.
    // Operators and record owners must still be active.
    $client->block()->save();
    $before = $this->counts();
    $unqualified = new OpportunityRecords($database, $manager, $account, $tenant, $allow, $allow, $allow, $allow, $nothing, $nothing);
    $this->refused(fn() => $unqualified->convert($id, $revision, $clientId, $documentId, 'original-request'), 'pipeline_conversion_unqualified');
    $policy->convert = FALSE;
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'pipeline_conversion_denied');
    $policy->convert = TRUE;
    $this->refused(fn() => $writer->convert($id, $revision - 1, $clientId, $documentId, 'original-request'), 'complete the SOW');
    $policy->reachable = FALSE;
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'private SOW access');
    $policy->reachable = TRUE;
    $this->container->get('state')->set('agency_conversion_test.hydrated_identity', [
      'id' => $clientId,
      'values' => $this->operator->toArray(),
    ]);
    $outer = $database->startTransaction();
    try {
      $this->refused(fn() => $preparation->documentBinding($clientId, $documentId), 'invalid subject');
    }
    finally {
      $outer->rollBack();
      unset($outer);
      $this->container->get('state')->delete('agency_conversion_test.hydrated_identity');
    }
    // The first provider callback must not rewrite a later subject before its
    // baseline is captured, turning an unapproved document into an approval.
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $database->update($table)->fields(['published' => 0])->condition('id', $documentId)->execute();
    }
    $this->container->get('state')->set('agency_conversion_test.hydrated_approval', $documentId);
    try {
      $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'conversion_provider_hydration_changed');
      $this->assertSame($before, $this->counts());
    }
    finally {
      $this->container->get('state')->delete('agency_conversion_test.hydrated_approval');
    }
    $policy->onIdentity = static function () use ($database, $documentId): void {
      foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
        $database->update($table)->fields(['published' => 1])->condition('id', $documentId)->execute();
      }
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'conversion_provider_predicates_changed');
    $this->assertSame($before, $this->counts());
    $policy->onIdentity = NULL;
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $database->update($table)->fields(['published' => 1])->condition('id', $documentId)->execute();
    }
    $outer = $database->startTransaction();
    $contacts->bindClient((int) $person->id(), (int) $person->getRevisionId(), (int) $this->operator->id(), 'Existing different client');
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'contact_client_conflict');
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $policy->evidence = static function (): void {
      throw new \LogicException('synthetic_conversion_evidence_failed');
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'synthetic_conversion_evidence_failed');
    $this->assertSame($before, $this->counts());
    $policy->evidence = static function () use ($database, $person): void {
      $database->update('agency_commercial_contact_revision')->fields(['label' => 'Changed conversion predecessor'])
        ->condition('revision_id', $person->getRevisionId())->execute();
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'contact_storage_changed');
    $this->assertSame($before, $this->counts());
    $policy->evidence = static function () use ($database, $person): void {
      $database->update('agency_commercial_contact')->fields(['client_user' => NULL, 'client_user_uuid' => NULL])
        ->condition('id', $person->id())->execute();
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'contact_storage_changed');
    $this->assertSame($before, $this->counts());
    $policy->evidence = static function () use ($database, $documentId): void {
      foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
        $database->update($table)->fields(['published' => 0])->condition('id', $documentId)->execute();
      }
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'approved signed SOW');
    $policy->evidence = NULL;
    $this->assertSame($before, $this->counts());
    $otherProfile = EntityTestRev::create(['type' => 'client', 'user_id' => $this->operator->id()]);
    $otherProfile->save();
    $policy->onIssue = function () use ($database, $profile, $otherProfile, $clientId): void {
      foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
        $database->update($table)->fields(['user_id' => $this->operator->id()])->condition('id', $profile->id())->execute();
        $database->update($table)->fields(['user_id' => $clientId])->condition('id', $otherProfile->id())->execute();
      }
    };
    try {
      $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'conversion_provider_predicates_changed');
      $this->assertSame($before, $this->counts());
    }
    finally {
      $policy->onIssue = NULL;
    }
    $policy->evidence = static function (): void {
      file_put_contents('private://signed.txt', 'Changed after original qualification');
    };
    try {
      $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'conversion_document_bytes_changed');
      $this->assertSame($before, $this->counts());
    }
    finally {
      $policy->evidence = NULL;
      file_put_contents('private://signed.txt', 'Synthetic executed agreement');
    }
    $policy->onReachable = static function () use ($database, $documentId): void {
      if ((int) $database->select('conversion_issues')->countQuery()->execute()->fetchField() > 0) {
        foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
          $database->update($table)->fields(['published' => 0])->condition('id', $documentId)->execute();
        }
      }
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'conversion_provider_predicates_changed');
    $policy->onReachable = NULL;
    $policy->evidence = static function () use ($database): void {
      $database->delete('conversion_issues')->execute();
    };
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'original-request'), 'synthetic_issuance_changed');
    $policy->evidence = NULL;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $writer->convert($id, $revision, $clientId, $documentId, 'original-request');
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $won = $writer->convert($id, $revision, $clientId, $documentId, 'original-request');
    $this->assertSame('won', $won->get('stage')->value);
    $this->assertSame($client->uuid(), $won->get('won_client_uuid')->value);
    $this->assertSame($document->uuid(), $won->get('document')->target_uuid);
    $this->assertSame(['person', 'organization', 'person'], array_column($won->get('contact')->getValue(), 'kind'));
    $this->assertSame((int) $document->getRevisionId(), (int) $won->get('document_revision')->value);
    $this->assertSame('original-request', $database->select('conversion_issues')->fields('conversion_issues', ['request_key'])->execute()->fetchField());
    $this->assertSame($client->uuid(), $database->select('agency_commercial_contact')->fields('agency_commercial_contact', ['client_user_uuid'])->condition('id', $person->id())->execute()->fetchField());
    $component = $database->select('agency_organization_commerce', 'c')->fields('c', ['client_user_uuid'])
      ->condition('organization_uuid', $organization->uuid())->orderBy('revision_id', 'DESC')->range(0, 1)->execute()->fetchField();
    $this->assertSame($client->uuid(), $component);
    $after = $this->counts();
    $retry = $writer->convert($id, $revision, $clientId, $documentId, 'different-retry-key');
    $this->assertSame((int) $won->getRevisionId(), (int) $retry->getRevisionId());
    $this->assertSame($after, $this->counts());
    $this->refused(fn() => $writer->convert($id, $revision, (int) $this->operator->id(), $documentId, 'wrong-client'), 'pipeline_conversion_conflict');
    $policy->reachable = FALSE;
    $this->refused(fn() => $writer->convert($id, $revision, $clientId, $documentId, 'withdrawn-retry'), 'private SOW access');
    $this->assertSame($after, $this->counts());
  }

  /**
   * Tracks business revisions, allocation, issuance and evidence together.
   */
  private function counts(): array {
    $database = $this->container->get('database');
    $result = [];
    foreach ([
      'agency_opportunity_revision', 'agency_commercial_contact_revision',
      'agency_organization_revision', 'agency_organization_commerce',
      'agency_migrate_identity_reservation', 'conversion_issues', 'conversion_evidence',
    ] as $table) {
      $result[] = (int) $database->select($table)->countQuery()->execute()->fetchField();
    }
    return $result;
  }

  /**
   * Expects the business refusal rather than an unrelated runtime failure.
   */
  private function refused(callable $operation, string $reason): void {
    try {
      $operation();
      $this->fail('An unqualified conversion succeeded.');
    }
    catch (\Throwable $error) {
      $this->assertStringContainsString($reason, $error->getMessage());
    }
  }

}
