<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\ContactPreflight;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use Drupal\agency_commercial\PipelineMigration\PipelinePreflight;
use Drupal\agency_commercial\PipelineMigration\PipelineProjection;
use Drupal\agency_commercial\PipelineMigration\PipelineHistory;
use Drupal\agency_commercial\PipelineMigration\PipelineLineageManifest;
use Drupal\agency_commercial\PipelineMigration\ActivityReceiptCopy;
use Drupal\agency_migrate\LineageStore;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\agency_pipeline_source_test\SourceRecord;
use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Database\Database;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reconstructs and copies independently stored pipeline history.
 *
 * Failure cases: lost/reordered revisions, contact order, date narrowing,
 * unverified document revisions, occupied identities and lost transactions.
 * Copy cases cover retained children, stale snapshots, extra rows and rollback.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PipelineProjectionTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_commercial', 'agency_pipeline_source_test', 'datetime', 'options',
  ];

  /**
   * Actual source revisions retain values, identity and structural ordering.
   */
  public function testProjection(): void {
    foreach (['crm_opportunity', 'crm_activity', 'agency_opportunity', 'agency_activity'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('agency_commercial', ['agency_activity_request']);
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/contact-source-history.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $empty = ['ids' => [], 'uuids' => [], 'revision_ids' => []];
    $contacts = ContactPreflight::preflight($fixture['source'], $fixture['crosswalk'], [
      'person' => $empty,
      'organization' => $empty,
    ]);
    $scope = [
      'host' => 'test-host',
      'tenant' => 'test-tenant',
      'tenant_uuid' => '90000000-0000-4000-8000-000000000001',
    ];
    $entities = $this->container->get('entity_type.manager');
    $opportunities = $entities->getStorage('crm_opportunity');
    $this->assertInstanceOf(ContentEntityStorageInterface::class, $opportunities);
    $opportunity = $opportunities->create([
      'title' => 'Synthetic opportunity',
      'owner' => $this->author->id(),
      'stage' => 'inbound',
      'source' => 'referral',
      'contact' => [21, 22, 21],
      'jira_keys' => ['SYN-1', 'SYN-1'],
      'next_action_at' => '2038-01-19T03:14:08',
      'expected_close_date' => '2038-02-28',
      'sow_document' => $this->author->id(),
      'sow_revision' => 7,
      'revision_user' => 0,
    ]);
    $this->assertInstanceOf(SourceRecord::class, $opportunity);
    $opportunity->save();
    $first = (int) $opportunity->getRevisionId();
    $opportunity->setNewRevision(TRUE);
    $opportunity->set('title', 'Revised synthetic opportunity')->save();
    $latest = (int) $opportunity->getRevisionId();
    $activities = $entities->getStorage('crm_activity');
    $this->assertInstanceOf(ContentEntityStorageInterface::class, $activities);
    $activity = $activities->create([
      'opportunity' => $opportunity->id(),
      'type' => 'note',
      'summary' => str_repeat('Retained text. ', 40),
      'occurred_at' => '0001-01-01T00:00:00',
      'created_by' => $this->author->id(),
      'revision_user' => 0,
      'idempotency_key' => hash('sha256', 'synthetic-actor:original-request'),
    ]);
    $this->assertInstanceOf(SourceRecord::class, $activity);
    $activity->save();
    $currentOpportunity = $opportunities->loadUnchanged($opportunity->id());
    $latestOpportunity = $opportunities->loadRevision($latest);
    $firstOpportunity = $opportunities->loadRevision($first);
    $currentActivity = $activities->loadUnchanged($activity->id());
    $this->assertInstanceOf(SourceRecord::class, $currentOpportunity);
    $this->assertInstanceOf(SourceRecord::class, $latestOpportunity);
    $this->assertInstanceOf(SourceRecord::class, $firstOpportunity);
    $this->assertInstanceOf(SourceRecord::class, $currentActivity);
    $source = [
      'host' => 'test-host',
      'tenant' => 'test-tenant',
      'opportunities' => [RevisionHistorySnapshot::capture($currentOpportunity, [$latestOpportunity, $firstOpportunity]),
      ],
      'activities' => [RevisionHistorySnapshot::capture($currentActivity, [$currentActivity]),
      ],
      'bindings' => [
        'user' => [(int) $this->author->id() => $this->author->uuid()],
        'crm_opportunity' => [(int) $opportunity->id() => $opportunity->uuid()],
        'crm_contact' => [],
      ],
    ];
    foreach ($contacts->records() as $root) {
      $source['bindings']['crm_contact'][$root['id']] = $root['uuid'];
    }
    $database = $this->container->get('database');
    $checks = 0;
    $preflight = new PipelinePreflight($database, $entities, function (array $actual) use (&$source, &$checks): void {
      $this->assertSame($source, $actual);
      $checks++;
    });
    $occupied = ['agency_opportunity' => $empty, 'agency_activity' => $empty];
    $documents = ['user' => [(int) $this->author->id() => [7 => $this->author->uuid()]]];
    $project = fn () => $preflight->project($source, $contacts, $scope, $occupied, $documents);
    $this->refused($project, 'pipeline_projection_transaction_required');
    $database->schema()->createTable('pipeline_copy_evidence', [
      'fields' => ['rows' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $transaction = $database->startTransaction();
    try {
      $projection = $project();
      $this->assertSame($source, $projection->inverse());
      $this->assertSame(2, $checks);
      $native = $projection->records();
      $this->assertSame([$latest, $first], array_keys($native['agency_opportunity'][$opportunity->uuid()]['revisions']));
      $nativeActivity = $native['agency_activity'][$activity->uuid()]['revisions'][(int) $activity->getRevisionId()]['fields'];
      $this->assertSame([['value' => -62135596800]], $nativeActivity['occurred_at']);
      $this->assertSame([['target_id' => 0]], $nativeActivity['revision_user']);
      $contactBindings = array_column($contacts->records(), NULL, 'id');
      $nativeOwned = $native;
      $ownedFields = &$nativeOwned['agency_activity'][$activity->uuid()]['revisions'][(int) $activity->getRevisionId()]['fields'];
      $ownedFields['owner_uid'] = [['value' => (int) $this->author->id()]];
      $ownedFields['owner_uuid'] = [['value' => $this->author->uuid()]];
      $restoreOwned = fn (array $records) => new PipelineProjection($scope, $records, $source['bindings'], $contactBindings, TRUE);
      $this->assertSame($source, $restoreOwned($nativeOwned)->inverse());
      $ownedFields['owner_uuid'] = [['value' => $this->operator->uuid()]];
      $this->refused($restoreOwned($nativeOwned)->inverse(...), 'pipeline_native_reference_changed');
      unset($ownedFields);
      $this->refused(fn () => $preflight->project($source, $contacts, $scope, $occupied, []), 'pipeline_document_revision_unverified');
      $badOccupancy = $occupied;
      $badOccupancy['agency_activity']['ids'] = [(int) $activity->id()];
      $this->refused(fn () => $preflight->project($source, $contacts, $scope, $badOccupancy, $documents), 'pipeline_identity_collision');
      // Explicit empty identity must never match an absent document binding.
      $original = $source;
      foreach ($source['opportunities'][0]['revisions'] as &$revision) {
        $revision['fields']['sow_document'][$revision['langcode']] = [['target_id' => NULL]];
      }
      unset($revision);
      $this->refused(fn () => $preflight->project($source, $contacts, $scope, $occupied, []), 'pipeline_document_revision_unverified');
      $source = $original;
      foreach (['0000-01-01T00:00:00', '2026-02-30T12:00:00', '2026-01-01T00:00:00Z'] as $date) {
        $revision = &$source['activities'][0]['revisions'][0];
        $revision['fields']['occurred_at'][$revision['langcode']] = [['value' => $date]];
        unset($revision);
        $this->refused(fn () => $preflight->project($source, $contacts, $scope, $occupied, $documents), 'pipeline_date_invalid');
      }
      $source = $original;
      $this->assertSame([], $entities->getStorage('agency_opportunity')->loadMultiple());
      $this->assertSame([], $entities->getStorage('agency_activity')->loadMultiple());
      $fault = new class() {

        /**
         * Simulates unavailable required evidence.
         */
        public bool $fail = TRUE;

        /**
         * Simulates a late callback changing copied history.
         */
        public bool $tamper = FALSE;

        /**
         * Keeps a callback-owned savepoint alive across the operation boundary.
         */
        public bool $retain = FALSE;

        /**
         * Retained callback transaction wrappers.
         */
        public array $children = [];

      };
      $copier = new PipelineHistory($database, $entities,
        function (PipelineProjection $candidate) use ($source): void {
          $this->assertSame($source, $candidate->inverse());
        },
        static function () use ($database, $fault): void {
          $database->insert('pipeline_copy_evidence')->fields(['rows' => 1])->execute();
          if ($fault->fail) {
            throw new CommercialRefusal('synthetic_pipeline_evidence_failure');
          }
          if ($fault->retain) {
            $fault->children[] = $database->startTransaction('synthetic_retained_child');
          }
          if ($fault->tamper) {
            $database->update('agency_activity_revision')->fields(['summary' => 'Changed by callback'])->execute();
          }
        },
      );
      $targetDefinition = $entities->getStorage('agency_activity')->getEntityType();
      $targetDefinition->set('base_table', 'unreviewed_activity');
      $this->refused(fn () => $copier->restore($projection), 'pipeline_history_layout_unreviewed');
      $targetDefinition->set('base_table', 'agency_activity');
      $this->refused(fn () => $copier->restore($projection), 'synthetic_pipeline_evidence_failure');
      $this->assertSame(0, (int) $database->select('agency_opportunity')->countQuery()->execute()->fetchField());
      $this->assertSame(0, (int) $database->select('pipeline_copy_evidence')->countQuery()->execute()->fetchField());
      $fault->fail = FALSE;
      $fault->retain = TRUE;
      $this->refused(fn () => $copier->restore($projection), 'pipeline_history_transaction_changed');
      $fault->children = [];
      $this->assertSame(0, (int) $database->select('agency_opportunity')->countQuery()->execute()->fetchField());
      $this->assertSame(0, (int) $database->select('pipeline_copy_evidence')->countQuery()->execute()->fetchField());
      $fault->retain = FALSE;
      $fault->tamper = TRUE;
      $this->refused(fn () => $copier->restore($projection), 'pipeline_history_changed');
      $this->assertSame(0, (int) $database->select('agency_activity')->countQuery()->execute()->fetchField());
      $fault->tamper = FALSE;
      $this->assertSame($source, $copier->restore($projection)->inverse());
      $this->assertSame($source, $copier->restore($projection)->inverse());
      $this->assertSame(1, (int) $database->select('pipeline_copy_evidence')->countQuery()->execute()->fetchField());
      $receipts = [
        [
          'request_key' => $activity->get('idempotency_key')->value,
          'input_hash' => hash('sha256', 'original-input-not-current-fields'),
          'activity_id' => (int) $activity->id(),
        ],
      ];
      $receiptFault = new class() {

        /**
         * Selects the next receipt evidence callback failure.
         */
        public string $mode = 'evidence';

      };
      $receiptChildren = [];
      $receiptCopy = new ActivityReceiptCopy($database,
        function (array $candidate, PipelineProjection $candidateProjection) use ($receipts, $projection): void {
          $this->assertSame($receipts, $candidate);
          $this->assertSame($projection, $candidateProjection);
        },
        static function () use ($database, $receiptFault, &$receiptChildren): void {
          $database->insert('pipeline_copy_evidence')->fields(['rows' => 2])->execute();
          if ($receiptFault->mode === 'evidence') {
            throw new CommercialRefusal('synthetic_receipt_evidence_failure');
          }
          if ($receiptFault->mode === 'child') {
            $receiptChildren[] = $database->startTransaction('receipt_retained_child');
          }
          if ($receiptFault->mode === 'tamper') {
            $database->update('agency_activity_request')->fields(['input_hash' => str_repeat('a', 64)])->execute();
          }
        },
      );
      foreach ([
        'evidence' => 'synthetic_receipt_evidence_failure',
        'child' => 'activity_receipt_transaction_changed',
        'tamper' => 'activity_receipt_changed',
      ] as $mode => $reason) {
        $receiptFault->mode = $mode;
        $this->refused(fn () => $receiptCopy->restore($receipts, $projection), $reason);
        $receiptChildren = [];
        $this->assertSame(0, (int) $database->select('agency_activity_request')->countQuery()->execute()->fetchField());
        $this->assertSame(1, (int) $database->select('pipeline_copy_evidence')->countQuery()->execute()->fetchField());
      }
      foreach (['activity_id' => 999, 'request_key' => str_repeat('b', 64), 'input_hash' => 'invalid'] as $field => $value) {
        $invalid = $receipts;
        $invalid[0][$field] = $value;
        $this->refused(fn () => ActivityReceiptCopy::normalize($invalid, $projection), 'activity_receipt_invalid');
      }
      $this->refused(fn () => ActivityReceiptCopy::normalize([$receipts[0], $receipts[0]], $projection), 'activity_receipt_invalid');
      $receiptFault->mode = '';
      $receiptCopy->restore($receipts, $projection);
      $receiptCopy->restore($receipts, $projection);
      $receiptCopy->reconcile($receipts, $projection, static function (): void {});
      $this->assertSame(2, (int) $database->select('pipeline_copy_evidence')->countQuery()->execute()->fetchField());
      $this->assertSame($receipts[0]['input_hash'], $database->select('agency_activity_request', 'r')->fields('r', ['input_hash'])->execute()->fetchField());
      $receiptTamper = $database->startTransaction();
      $database->update('agency_activity_request')->fields(['input_hash' => str_repeat('c', 64)])->execute();
      $this->refused(fn () => $receiptCopy->restore($receipts, $projection), 'activity_receipt_conflict');
      $this->refused(fn () => $receiptCopy->reconcile($receipts, $projection, static function (): void {}), 'activity_receipt_changed');
      $receiptTamper->rollBack();
      $manifests = PipelineLineageManifest::create($projection);
      $encoded = json_encode($manifests, JSON_THROW_ON_ERROR);
      $this->assertStringNotContainsString('Revised synthetic opportunity', $encoded);
      $this->assertStringNotContainsString('Retained text.', $encoded);
      $this->assertArrayNotHasKey('crm_contact', $manifests['agency_activity'][$activity->uuid()]['pipeline_projection']['bindings']);
      $lineage = $this->container->get('agency_migrate.lineage');
      $this->assertInstanceOf(LineageStore::class, $lineage);
      $retained = [];
      foreach ($manifests as $type => $rows) {
        $retained[$type] = [];
        foreach ($rows as $uuid => $manifest) {
          $sourceType = $manifest['pipeline_projection']['mapping']['source_type'];
          $sourceRecord = $entities->getStorage($sourceType)->load($manifest['id']);
          $targetRecord = $entities->getStorage($type)->load($manifest['id']);
          $this->assertInstanceOf(ContentEntityInterface::class, $sourceRecord);
          $this->assertInstanceOf(ContentEntityInterface::class, $targetRecord);
          $lineage->record('synthetic-pipeline-copy', $sourceRecord, $targetRecord, hash('sha256', $encoded), $manifest);
          $row = $lineage->bySource($sourceType, $manifest['id']);
          $this->assertIsArray($row);
          $retained[$type][$uuid] = $lineage->manifest($row);
        }
      }
      $this->assertSame($manifests, $retained);
      $readChecks = 0;
      $readGuard = static function () use (&$readChecks): void {
        $readChecks++;
      };
      $read = fn () => PipelineLineageManifest::reconstruct($retained, $scope, $copier, $readGuard);
      $reconstructed = $read()->inverse();
      $this->assertSame(2, $readChecks);
      // Global binding order is metadata; business fields retain exact order.
      $this->assertSame($source['opportunities'], $reconstructed['opportunities']);
      $this->assertSame($source['activities'], $reconstructed['activities']);
      $this->assertSame($manifests, PipelineLineageManifest::create($read()));
      $denied = static function (): void {
        throw new CommercialRefusal('synthetic_lineage_guard_denied');
      };
      $this->refused(fn () => PipelineLineageManifest::reconstruct($retained, $scope, $copier, $denied), 'synthetic_lineage_guard_denied');
      $wrongScope = $scope;
      $wrongScope['tenant'] = 'another-tenant';
      $this->refused(fn () => PipelineLineageManifest::reconstruct($retained, $wrongScope, $copier, $readGuard), 'pipeline_lineage_mapping_invalid');
      $altered = $retained;
      $altered['agency_activity'][$activity->uuid()]['revisions'][(int) $activity->getRevisionId()]['digest'] = str_repeat('0', 64);
      $this->refused(fn () => PipelineLineageManifest::reconstruct($altered, $scope, $copier, $readGuard), 'pipeline_lineage_drift');
      $altered = $retained;
      $altered['agency_activity'] = [];
      $this->refused(fn () => PipelineLineageManifest::reconstruct($altered, $scope, $copier, $readGuard), 'pipeline_history_changed');
      $copiedRows = [];
      foreach (['agency_opportunity', 'agency_activity'] as $type) {
        $targetStorage = $entities->getStorage($type);
        $this->assertInstanceOf(IdentityPreservingStorage::class, $targetStorage);
        foreach ($targetStorage->getTableMapping()->getTableNames() as $table) {
          $copiedRows[$table] = array_map(static fn(object $row): array => (array) $row,
            $database->select($table, 'r')->fields('r')->execute()->fetchAll());
        }
      }
      $extra = $database->startTransaction();
      $extraRow = $database->select('agency_opportunity__contact', 'c')->fields('c')->range(0, 1)->execute()->fetchAssoc();
      $this->assertIsArray($extraRow);
      $extraRow['delta'] = 99;
      $database->insert('agency_opportunity__contact')->fields($extraRow)->execute();
      $this->refused(fn () => $copier->restore($projection), 'pipeline_history_conflict');
      $this->refused($read, 'pipeline_history_changed');
      $extra->rollBack();
      $database->update('agency_activity_revision')->fields(['summary' => 'Substituted stored history'])->execute();
      $this->refused(fn () => $copier->restore($projection), 'pipeline_history_conflict');
      $this->refused($read, 'pipeline_history_changed');
      // Consistent base/history tampering passes SQL shape but not the digest.
      $database->update('agency_activity')->fields(['summary' => 'Substituted stored history'])->execute();
      $this->refused($read, 'pipeline_lineage_drift');
    }
    finally {
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $database->select('agency_opportunity')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('pipeline_copy_evidence')->countQuery()->execute()->fetchField());
    // A committed copy can become visible after an older caller snapshot.
    if ($database->driver() === 'mysql') {
      $database->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    Database::addConnectionInfo('pipeline_retry', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'pipeline_retry');
    $retry = $database->startTransaction();
    try {
      $this->assertSame(0, (int) $database->select('agency_opportunity')->countQuery()->execute()->fetchField());
      $publication = $other->startTransaction();
      foreach ($copiedRows as $table => $rows) {
        foreach ($rows as $row) {
          $other->insert($table)->fields($row)->execute();
        }
      }
      TransactionScope::commit($publication);
      $this->assertSame($source, $copier->restore($projection)->inverse());
      $this->assertSame($manifests, PipelineLineageManifest::create($read()));
    }
    finally {
      $retry->rollBack();
      Database::closeConnection('default', 'pipeline_retry');
      Database::removeConnection('pipeline_retry');
    }
    $transaction = $database->startTransaction();
    $lost = new PipelinePreflight($database, $entities, static function () use ($database): void {
      $database->getClientConnection()->rollBack();
    });
    $this->refused(fn () => $lost->project($source, $contacts, $scope, $occupied, $documents), 'pipeline_projection_transaction_changed');
    TransactionScope::rollBack($database, $transaction);
    unset($transaction);
  }

  /**
   * Asserts the specific refusal without swallowing assertion failures.
   */
  private function refused(\Closure $operation, string $reason): void {
    try {
      $operation();
    }
    catch (CommercialRefusal $error) {
      $this->assertSame($reason, $error->getMessage());
      return;
    }
    $this->fail('Expected refusal: ' . $reason);
  }

}
