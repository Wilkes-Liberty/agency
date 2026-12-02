<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\ContactPreflight;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\agency_commercial\PipelineMigration\PipelinePreflight;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\agency_pipeline_source_test\SourceRecord;
use Drupal\Core\Entity\ContentEntityStorageInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reconstructs independently stored source history into native typed values.
 *
 * Failure cases: lost/reordered revisions, contact order, date narrowing,
 * unverified document revisions, occupied identities and lost transactions.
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
    }
    finally {
      $transaction->rollBack();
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
