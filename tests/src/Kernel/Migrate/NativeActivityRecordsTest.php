<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ActivityRecords;
use Drupal\agency_commercial\ActivityReceipts;
use Drupal\agency_commercial\ContactMigration\ContactPreflight;
use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\OpportunityRecords;
use Drupal\agency_commercial\PipelineMigration\ActivityReceiptCopy;
use Drupal\agency_commercial\PipelineMigration\PipelineHistory;
use Drupal\agency_commercial\PipelineMigration\PipelinePreflight;
use Drupal\agency_commercial\PipelineWriteGuards;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\agency\Storage\TransactionBoundary;
use Drupal\agency_pipeline_source_test\SourceRecord;
use Drupal\Core\Database\Database;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Native activity retry, correction, current authorization and atomic evidence.
 *
 * Refusal cases are recorded before implementation in NATIVE_ACTIVITY_WRITES.
 * These synthetic policies do not qualify a host authority transition.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class NativeActivityRecordsTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial', 'options',
    'agency_pipeline_source_test', 'datetime',
  ];

  /**
   * Exercises actual receipt rows and revised history through native commands.
   */
  public function testNativeActivityCommands(): void {
    $this->container->get('state')->set('agency_migrate_test.native_pipeline', TRUE);
    $manager = $this->container->get('entity_type.manager');
    $manager->clearCachedDefinitions();
    $this->installEntitySchema('agency_opportunity');
    $this->installEntitySchema('agency_activity');
    $this->installSchema('agency_commercial', ['agency_activity_request']);
    $database = $this->container->get('database');
    $authority = $this->container->get('agency_migrate.authority');
    $authority->register('crm', 'Synthetic native activity qualification.');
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
    $this->container->set('agency_migrate.shared_identity_allocator', new SharedIdentityAllocator(
      $database, $authority, $this->container->get('agency_migrate.host_writer_fence'), $spaces));
    $manager->clearCachedDefinitions();
    $database->schema()->createTable('activity_command_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'uuid' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $tenant = '10000000-0000-4000-8000-000000000001';
    $account = $this->container->get('current_user');
    $policy = (object) [
      'allowed' => TRUE,
      'parentAllowed' => TRUE,
      'onEvidence' => NULL,
      'onAuthorize' => NULL,
      'transitionAllowed' => TRUE,
      'onOpportunityEvidence' => NULL,
    ];
    $activities = new ActivityRecords($database, $manager, $account, $tenant,
      static function (Activity $record) use ($policy): bool {
        if ($policy->onAuthorize !== NULL) {
          ($policy->onAuthorize)($record);
        }
        return $policy->allowed;
      },
      static fn(): bool => $policy->parentAllowed,
      static function (): void {},
      static function (Activity $record) use ($database, $policy): void {
        $database->insert('activity_command_evidence')->fields(['uuid' => $record->uuid()])->execute();
        if ($policy->onEvidence !== NULL) {
          ($policy->onEvidence)($record);
        }
      });
    $opportunities = new OpportunityRecords($database, $manager, $account, $tenant,
      static fn(): bool => TRUE, static fn(): bool => TRUE, static fn(): bool => TRUE,
      static fn(): bool => TRUE, static function (): void {},
      static function () use ($policy): void {
        if ($policy->onOpportunityEvidence !== NULL) {
          ($policy->onOpportunityEvidence)();
        }
      }, [], $activities, static fn(): bool => $policy->transitionAllowed);
    Database::addConnectionInfo('native_stage_other', 'default', $database->getConnectionOptions());
    try {
      $foreign = new ActivityRecords(Database::getConnection('default', 'native_stage_other'), $manager, $account, $tenant,
        static fn(): bool => TRUE, static fn(): bool => TRUE,
        static function (): void {}, static function (): void {});
      $this->refused(fn() => new OpportunityRecords($database, $manager, $account, $tenant,
        static fn(): bool => TRUE, static fn(): bool => TRUE, static fn(): bool => TRUE,
        static fn(): bool => TRUE, static function (): void {}, static function (): void {}, [], $foreign),
        'pipeline_activity_composition_invalid');
    }
    finally {
      Database::removeConnection('native_stage_other');
    }
    $input = [
      'client_user' => $this->author->id(),
      'type' => 'note',
      'summary' => 'Original note',
      'occurred_at' => '1970-01-01T00:00:00',
    ];
    $request = 'request-original-0001';
    $this->refused(fn() => $activities->append($input, $request), 'pipeline_writer_unqualified');
    $this->container->set('agency_commercial.pipeline_write_guard', new PipelineWriteGuards($opportunities, $activities));
    $this->copiedHistory($activities, $tenant);
    $storage = $manager->getStorage('agency_activity');
    $this->assertInstanceOf(SharedIdentityStorage::class, $storage);
    $this->refused(fn() => $storage->create([])->save(), 'pipeline_writer_unqualified');
    $record = $activities->append($input, $request);
    $id = (int) $record->id();
    $revision = (int) $record->getRevisionId();
    $this->assertSame(0, (int) $record->get('occurred_at')->value);
    $this->assertSame($this->operator->uuid(), $record->get('created_by_uuid')->value);
    $this->assertSame($this->author->uuid(), $record->get('client_user_uuid')->value);
    $key = hash('sha256', $this->operator->id() . ':' . $request);
    $sorted = $input;
    ksort($sorted);
    $hash = hash('sha256', json_encode($sorted, JSON_THROW_ON_ERROR));
    $row = $database->select('agency_activity_request', 'r')->fields('r')->condition('request_key', $key)->execute()->fetchAssoc();
    $this->assertSame($hash, $row['input_hash']);
    $this->assertSame($id, (int) $row['activity_id']);
    $before = $this->counts();
    $replay = $activities->append($input, $request);
    $this->assertSame($id, (int) $replay->id());
    $this->assertSame($revision, (int) $replay->getRevisionId());
    $this->assertSame($before, $this->counts());
    $this->refused(fn() => $activities->append(['summary' => 'Different'] + $input, $request), 'activity_request_payload_changed');
    $policy->allowed = FALSE;
    $this->refused(fn() => $activities->append($input, $request), 'pipeline_access_denied');
    $policy->allowed = TRUE;
    $policy->parentAllowed = FALSE;
    $this->refused(fn() => $activities->append($input, $request), 'activity_parent_access_denied');
    $policy->parentAllowed = TRUE;
    $this->assertSame($before, $this->counts());
    $this->refused(fn() => $activities->correct($id, $revision, ['summary' => 'Correction'], ''), 'activity_correction_reason_required');
    $this->refused(fn() => $activities->correct($id, $revision, ['summary' => 'Correction'], 'Reason', TRUE), 'activity_correction_reason_required');
    $this->refused(fn() => $activities->correct($id, $revision, ['client_user' => $this->operator->id()], 'Reason'), 'activity_field_not_editable');
    $corrected = $activities->correct($id, $revision, ['summary' => 'Correction'], 'Clarified note');
    $this->assertGreaterThan($revision, (int) $corrected->getRevisionId());
    $this->assertSame('Clarified note', $corrected->getRevisionLogMessage());
    $historical = $storage->loadRevision($revision);
    $this->assertInstanceOf(Activity::class, $historical);
    $this->assertSame('Original note', $historical->get('summary')->value);
    $replay = $activities->append($input, $request);
    $this->assertSame('Correction', $replay->get('summary')->value);
    $this->assertSame((int) $corrected->getRevisionId(), (int) $replay->getRevisionId());
    $this->refused(fn() => $activities->correct($id, $revision, ['summary' => 'Stale'], 'Reason'), 'This record changed');
    $database->delete('agency_activity_request')->condition('request_key', $key)->execute();
    $this->refused(fn() => $activities->append($input, $request), 'activity_receipt_missing');
    $this->assertSame(0, (int) $database->select('agency_activity_request', 'r')->condition('request_key', $key)->countQuery()->execute()->fetchField());
    // Restore the copied original receipt, never derive it from current fields.
    $database->insert('agency_activity_request')->fields($row)->execute();
    $database->update('agency_activity_request')->fields(['activity_id' => $id + 10000])->condition('request_key', $key)->execute();
    $this->refused(fn() => $activities->append($input, $request), 'activity_record_unavailable');
    $database->update('agency_activity_request')->fields(['activity_id' => $id])->condition('request_key', $key)->execute();
    $database->update('users')->fields(['uuid' => '20000000-0000-4000-8000-000000000002'])->condition('uid', $this->operator->id())->execute();
    $this->refused(fn() => $activities->append($input, $request), 'activity_receipt_identity_changed');
    $database->update('users')->fields(['uuid' => $this->operator->uuid()])->condition('uid', $this->operator->id())->execute();
    $opportunity = $opportunities->create([
      'title' => 'Activity parent',
      'organization_name' => 'Example organization',
      'owner_uid' => $this->operator->id(),
      'source' => 'referral',
      'next_action' => 'Discuss scope',
      'next_action_at' => '2027-01-02T09:00:00',
    ]);
    $form = [
      'opportunity' => [['target_id' => (string) $opportunity->id()]],
      'client_user' => [],
      'type' => [['value' => 'note']],
      'summary' => [['value' => 'Form note']],
      'occurred_at' => [['value' => '1969-12-31T23:59:59']],
    ];
    $formRecord = $activities->append($form, 'request-form-0000001');
    $this->assertSame(-1, (int) $formRecord->get('occurred_at')->value);
    $this->assertSame($opportunity->uuid(), $formRecord->get('opportunity_uuid')->value);
    $this->assertSame((int) $formRecord->id(), (int) $activities->append($form, 'request-form-0000001')->id());
    $this->refused(fn() => $activities->append(['opportunity' => $opportunity->id()] + $input, 'request-both-000001'), 'activity_parent_invalid');
    $before = $this->counts();
    $policy->onEvidence = static function (): void {
      throw new \LogicException('synthetic_evidence_failed');
    };
    $this->refused(fn() => $activities->append($input, 'request-failure-0001'), 'synthetic_evidence_failed');
    $policy->onEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $activities->append($input, 'request-rollback-001');
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $policy->onEvidence = static function (Activity $record) use ($database): void {
      $database->update('agency_activity')->fields(['summary' => 'Unexpected SQL'])->condition('id', $record->id())->execute();
    };
    $this->refused(fn() => $activities->append($input, 'request-tamper-00001'), 'contact_storage_changed');
    $policy->onEvidence = static function () use ($activities, $input): void {
      $activities->append($input, 'request-reentry-0001');
    };
    $this->refused(fn() => $activities->append($input, 'request-outer-000001'), 'contact_writer_reentrant');
    $policy->onEvidence = static function (Activity $record): void {
      $record->save();
    };
    $this->refused(fn() => $activities->append($input, 'request-resave-00001'), 'pipeline_writer_unqualified');
    $policy->onEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $capture = (object) ['prior' => NULL];
    $policy->onAuthorize = static function (Activity $record) use ($capture, $corrected): void {
      if ((int) $record->getRevisionId() === (int) $corrected->getRevisionId()) {
        $capture->prior = $record;
      }
    };
    $policy->onEvidence = static function () use ($database, $capture): void {
      if (!$capture->prior instanceof Activity) {
        throw new \LogicException('synthetic_prior_not_captured');
      }
      $capture->prior->set('summary', 'Altered predecessor');
      $database->update('agency_activity_revision')->fields(['summary' => 'Altered predecessor'])
        ->condition('revision_id', $capture->prior->getRevisionId())->execute();
    };
    $this->refused(fn() => $activities->correct($id, (int) $corrected->getRevisionId(), ['summary' => 'Another correction'], 'Reason'), 'activity_prior_history_changed');
    $policy->onAuthorize = $policy->onEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $this->competingClaim(FALSE);
    $this->competingClaim(TRUE);
    $this->stageMoves($opportunities, $policy);
  }

  /**
   * Stage movement composes required activity and preserves historical order.
   */
  private function stageMoves(OpportunityRecords $opportunities, \stdClass $policy): void {
    $database = $this->container->get('database');
    $record = $opportunities->create([
      'title' => 'Progression example',
      'organization_name' => 'Example organization',
      'owner_uid' => $this->operator->id(),
      'source' => 'referral',
      'next_action' => 'Discuss scope',
      'next_action_at' => '2027-01-02T09:00:00',
    ]);
    $id = (int) $record->id();
    $vid = (int) $record->getRevisionId();
    $this->refused(fn() => $opportunities->move($id, $vid, 'won', 'Bypass'), 'pipeline_transition_invalid');
    $this->refused(fn() => $opportunities->move($id, $vid, 'inbound', 'Same stage'), 'pipeline_transition_invalid');
    $this->refused(fn() => $opportunities->move($id, $vid, 'discovery', 'Skip'), 'pipeline_transition_skip');
    $this->refused(fn() => $opportunities->move($id, $vid, 'qualified', ''), 'pipeline_transition_invalid');
    $policy->transitionAllowed = FALSE;
    $this->refused(fn() => $opportunities->move($id, $vid, 'qualified', 'Denied'), 'pipeline_transition_denied');
    $policy->transitionAllowed = TRUE;
    $before = $this->counts();
    $qualified = $opportunities->move($id, $vid, 'qualified', 'Verified interest');
    $this->assertSame('qualified', $qualified->get('stage')->value);
    $this->assertSame('Verified interest', $qualified->get('outcome_reason')->value);
    $this->assertSame($before['agency_activity'] + 1, $this->counts()['agency_activity']);
    $this->assertSame($before['activity_command_evidence'] + 1, $this->counts()['activity_command_evidence']);
    $this->refused(fn() => $opportunities->move($id, $vid, 'qualified', 'Stale'), 'This record changed');
    $qualifiedVid = (int) $qualified->getRevisionId();
    $parked = $opportunities->move($id, $qualifiedVid, 'parked', 'Awaiting response');
    $parkedVid = (int) $parked->getRevisionId();
    $this->refused(fn() => $opportunities->move($id, $parkedVid, 'sow', 'Skip holding'), 'pipeline_transition_skip');
    $before = $this->counts();
    $policy->onEvidence = static function (): void {
      throw new \LogicException('synthetic_stage_activity_failed');
    };
    $this->refused(fn() => $opportunities->move($id, $parkedVid, 'discovery', 'Reopen'), 'synthetic_stage_activity_failed');
    $policy->onEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $policy->onOpportunityEvidence = static function () use ($database, $qualifiedVid): void {
      $database->update('agency_opportunity_revision')->fields(['stage' => 'sow'])->condition('revision_id', $qualifiedVid)->execute();
    };
    $this->refused(fn() => $opportunities->move($id, $parkedVid, 'discovery', 'Changed history'), 'pipeline_stage_history_changed');
    $policy->onOpportunityEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $policy->onOpportunityEvidence = static function () use ($database, $id): void {
      $activity = $database->select('agency_activity', 'a')->fields('a', ['id'])->condition('opportunity_id', $id)
        ->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchField();
      $database->delete('agency_activity_request')->condition('activity_id', $activity)->execute();
      $database->delete('agency_activity_revision')->condition('id', $activity)->execute();
      $database->delete('agency_activity')->condition('id', $activity)->execute();
    };
    $this->refused(fn() => $opportunities->move($id, $parkedVid, 'discovery', 'Missing activity'), 'contact_storage_changed');
    $this->assertSame($before, $this->counts());
    $policy->onOpportunityEvidence = static function () use ($database, $id): void {
      $activity = $database->select('agency_activity', 'a')->fields('a', ['id'])->condition('opportunity_id', $id)
        ->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchField();
      $database->update('agency_activity_request')->fields(['input_hash' => hash('sha256', 'Changed receipt')])
        ->condition('activity_id', $activity)->execute();
    };
    $this->refused(fn() => $opportunities->move($id, $parkedVid, 'discovery', 'Changed receipt'), 'activity_receipt_changed');
    $policy->onOpportunityEvidence = NULL;
    $this->assertSame($before, $this->counts());
    $outer = $database->startTransaction();
    $opportunities->move($id, $parkedVid, 'discovery', 'Caller rollback');
    $outer->rollBack();
    unset($outer);
    $this->assertSame($before, $this->counts());
    $discovery = $opportunities->move($id, $parkedVid, 'discovery', 'Reopened');
    $backward = $opportunities->move($id, (int) $discovery->getRevisionId(), 'inbound', 'Requalify scope');
    $this->assertSame('inbound', $backward->get('stage')->value);
  }

  /**
   * Competing connections wait for both successful and rolled-back claims.
   */
  private function competingClaim(bool $rollback): void {
    $database = $this->container->get('database');
    $key = hash('sha256', $rollback ? 'rolled-back-claim' : 'completed-claim');
    $hash = hash('sha256', 'synthetic-original-input');
    $receipts = new ActivityReceipts($database);
    $transaction = $database->startTransaction();
    $this->assertNull($receipts->claim($key, $hash));
    $vendor = dirname($this->root) . '/vendor';
    if (!is_file($vendor . '/autoload.php')) {
      $vendor = $this->root . '/vendor';
    }
    $ready = sys_get_temp_dir() . '/agency-receipt-' . bin2hex(random_bytes(8));
    $process = new Process([
      PHP_BINARY,
      dirname(__DIR__, 3) . '/fixtures/migrate/activity-receipt-worker.php',
      $this->root,
      $vendor,
    ]);
    $process->setInput(json_encode([
      'database' => $database->getConnectionOptions(),
      'ready' => $ready,
      'key' => $key,
      'hash' => $hash,
    ], JSON_THROW_ON_ERROR));
    $process->setTimeout(15);
    try {
      $process->start();
      $deadline = microtime(TRUE) + 10;
      while (!is_file($ready)) {
        if (!$process->isRunning() || microtime(TRUE) > $deadline) {
          $this->fail('Receipt worker did not start: ' . $process->getOutput() . $process->getErrorOutput());
        }
        usleep(20000);
      }
      usleep(150000);
      $this->assertTrue($process->isRunning(), $process->getOutput() . $process->getErrorOutput());
      $this->assertSame('', $process->getOutput());
      if ($rollback) {
        $transaction->rollBack();
        $transaction = NULL;
      }
      else {
        $receipts->complete($key, $hash, 111);
        TransactionBoundary::commit($transaction);
        $transaction = NULL;
      }
      $this->assertSame(0, $process->wait(), $process->getOutput() . $process->getErrorOutput());
      $other = json_decode($process->getOutput(), TRUE, 16, JSON_THROW_ON_ERROR);
      $this->assertSame(['owned' => $rollback, 'id' => $rollback ? 777 : 111], $other);
    }
    finally {
      if ($transaction !== NULL) {
        $transaction->rollBack();
      }
      $process->stop(1);
      @unlink($ready);
    }
  }

  /**
   * Copies actual legacy history/receipts, then replays and corrects natively.
   */
  private function copiedHistory(ActivityRecords $activities, string $tenant): void {
    $this->installEntitySchema('crm_activity');
    $database = $this->container->get('database');
    $entities = $this->container->get('entity_type.manager');
    $input = [
      'client_user' => $this->author->id(),
      'type' => 'note',
      'summary' => 'Copied original input',
      'occurred_at' => '1969-12-31T23:59:59',
    ];
    $request = 'request-copied-00001';
    $key = hash('sha256', $this->operator->id() . ':' . $request);
    $sorted = $input;
    ksort($sorted);
    $hash = hash('sha256', json_encode($sorted, JSON_THROW_ON_ERROR));
    $legacy = $entities->getStorage('crm_activity')->create($input + [
      'created_by' => $this->operator->id(),
      'revision_user' => 0,
      'idempotency_key' => $key,
    ]);
    $this->assertInstanceOf(SourceRecord::class, $legacy);
    $legacy->save();
    $legacy = $entities->getStorage('crm_activity')->loadUnchanged($legacy->id());
    $this->assertInstanceOf(SourceRecord::class, $legacy);
    $source = [
      'host' => 'test-host',
      'tenant' => 'test-tenant',
      'opportunities' => [],
      'activities' => [RevisionHistorySnapshot::capture($legacy, [$legacy])],
      'bindings' => [
        'user' => [
          (int) $this->operator->id() => $this->operator->uuid(),
          (int) $this->author->id() => $this->author->uuid(),
        ],
        'crm_opportunity' => [],
        'crm_contact' => [],
      ],
    ];
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/contact-source-history.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $empty = ['ids' => [], 'uuids' => [], 'revision_ids' => []];
    $contacts = ContactPreflight::preflight($fixture['source'], $fixture['crosswalk'], [
      'person' => $empty,
      'organization' => $empty,
    ]);
    $preflight = new PipelinePreflight($database, $entities, static function (): void {});
    $transaction = $database->startTransaction();
    $projection = $preflight->project($source, $contacts, [
      'host' => 'test-host',
      'tenant' => 'test-tenant',
      'tenant_uuid' => $tenant,
    ], ['agency_opportunity' => $empty, 'agency_activity' => $empty], []);
    (new PipelineHistory($database, $entities, static function (): void {}, static function (): void {}))->restore($projection);
    (new ActivityReceiptCopy($database, static function (): void {}, static function (): void {}))->restore([
      ['request_key' => $key, 'input_hash' => $hash, 'activity_id' => (int) $legacy->id()],
    ], $projection);
    TransactionScope::commit($transaction);
    $replay = $activities->append($input, $request);
    $this->assertSame($legacy->uuid(), $replay->uuid());
    $this->assertTrue($replay->get('owner_uid')->isEmpty());
    $this->assertTrue($replay->get('owner_uuid')->isEmpty());
    $corrected = $activities->correct((int) $replay->id(), (int) $replay->getRevisionId(), ['summary' => 'Corrected copied activity'], 'Clarified original');
    $this->assertTrue($corrected->get('owner_uid')->isEmpty());
    $this->assertTrue($corrected->get('owner_uuid')->isEmpty());
    $this->assertSame('Corrected copied activity', $activities->append($input, $request)->get('summary')->value);
  }

  /**
   * Returns every row family that must roll back with the command.
   */
  private function counts(): array {
    $database = $this->container->get('database');
    $counts = [];
    foreach ([
      'agency_activity', 'agency_activity_revision', 'agency_activity_request',
      'activity_command_evidence', 'agency_migrate_identity_reservation',
      'agency_opportunity', 'agency_opportunity_revision',
    ] as $table) {
      $counts[$table] = (int) $database->select($table, 't')->countQuery()->execute()->fetchField();
    }
    return $counts;
  }

  /**
   * Asserts a refusal even when Drupal storage wraps the underlying exception.
   */
  private function refused(\Closure $operation, string $message): void {
    try {
      $operation();
    }
    catch (\Throwable $error) {
      $this->assertStringContainsString($message, $error->getMessage());
      return;
    }
    $this->fail('Expected refusal: ' . $message);
  }

}
