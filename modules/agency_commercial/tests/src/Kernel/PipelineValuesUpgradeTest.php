<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_commercial\Kernel;

use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\CommercialRecord;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\NativePipelineFields;
use Drupal\agency_commercial\PipelineStorageUpgrade;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Utility\UpdateException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies additive installed history, reference values and revision metadata.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PipelineValuesUpgradeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_commercial', 'agency_pipeline_storage_test'];

  /**
   * Installs the explicit synthetic storage-fixture permit.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->set('agency_commercial.pipeline_write_guard', new PipelineStorageFixtureGuard());
  }

  /**
   * Existing histories survive upgrade, refusal and a completed-addition retry.
   */
  public function testPopulatedPipelineUpgrade(): void {
    $state = $this->container->get('state');
    $state->set('agency_pipeline_storage_test.legacy_values', TRUE);
    $manager = $this->container->get('entity_type.manager');
    $fields = $this->container->get('entity_field.manager');
    $updates = $this->container->get('entity.definition_update_manager');
    $manager->clearCachedDefinitions();
    $fields->clearCachedFieldDefinitions();
    $this->installEntitySchema('user');
    $this->installEntitySchema('agency_opportunity');
    $this->installEntitySchema('agency_activity');
    $opportunity = $manager->getStorage('agency_opportunity');
    $activity = $manager->getStorage('agency_activity');
    $this->assertInstanceOf(IdentityPreservingStorage::class, $opportunity);
    $this->assertInstanceOf(IdentityPreservingStorage::class, $activity);
    $uuid = '00000000-0000-4000-8000-000000000017';
    $base = [
      'id' => 17,
      'uuid' => $uuid,
      'created' => 1700000000,
      'changed' => 1700000001,
      'owner_uid' => 9,
      'stage' => 'propose',
      'amount' => '12.34',
      'status' => 'open',
      'revision_created' => 1700000001,
    ];
    $first = $opportunity->create($base + [
      'revision_id' => 41,
      'revision_default' => 0,
      'title' => 'First retained title',
    ]);
    $second = $opportunity->create($base + [
      'revision_id' => 42,
      'revision_default' => 1,
      'title' => 'Second retained title',
    ]);
    $this->assertInstanceOf(CommercialRecord::class, $first);
    $this->assertInstanceOf(CommercialRecord::class, $second);
    $this->insertOldRow($opportunity, $first, 'agency_opportunity_revision');
    $this->insertOldRow($opportunity, $second, 'agency_opportunity_revision');
    $this->insertOldRow($opportunity, $second, 'agency_opportunity');
    $record = $activity->create([
      'id' => 27,
      'uuid' => '00000000-0000-4000-8000-000000000027',
      'revision_id' => 51,
      'revision_default' => 1,
      'created' => 1700000000,
      'changed' => 1700000001,
      'owner_uid' => 5,
      'opportunity_uuid' => $uuid,
      'kind' => 'note',
      'summary' => 'Retained activity',
      'occurred_at' => 1700000002,
      'revision_created' => 1700000002,
    ]);
    $this->assertInstanceOf(CommercialRecord::class, $record);
    $this->insertOldRow($activity, $record, 'agency_activity');
    $this->insertOldRow($activity, $record, 'agency_activity_revision');
    $before = $this->rows();
    $state->set('agency_pipeline_storage_test.legacy_values', FALSE);
    $manager->clearCachedDefinitions();
    $fields->clearCachedFieldDefinitions();
    $upgrade = new PipelineStorageUpgrade($updates, $manager, $fields);
    // Drift in the second entity must refuse before adding fields to the first.
    $wrong = NativePipelineFields::additions('agency_activity')['tenant_uuid']->setSetting('max_length', 35);
    $updates->installFieldStorageDefinition('tenant_uuid', 'agency_activity', 'agency_commercial', $wrong);
    try {
      $upgrade->apply();
      $this->fail('A drifted installed addition must refuse the whole plan.');
    }
    catch (UpdateException $error) {
      $this->assertStringContainsString('installed pipeline field', $error->getMessage());
    }
    $this->assertNull($updates->getFieldStorageDefinition('tenant_uuid', 'agency_opportunity'));
    // Replace only the empty synthetic drift fixture, then simulate a retry
    // after one correctly completed addition. Production never removes fields.
    $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('tenant_uuid', 'agency_activity'));
    $correct = NativePipelineFields::additions('agency_activity')['tenant_uuid'];
    $updates->installFieldStorageDefinition('tenant_uuid', 'agency_activity', 'agency_commercial', $correct);
    $upgrade->apply();
    $upgrade->apply();
    foreach ($this->rows() as $table => $rows) {
      foreach ($rows as $index => $row) {
        $this->assertSame($before[$table][$index], array_intersect_key($row, $before[$table][$index]));
        foreach (array_diff_key($row, $before[$table][$index]) as $added) {
          $this->assertNull($added);
        }
      }
    }
    $opportunity = $manager->getStorage('agency_opportunity');
    $this->assertInstanceOf(IdentityPreservingStorage::class, $opportunity);
    $opportunity->resetCache();
    $loaded = $opportunity->load(17);
    $this->assertInstanceOf(Opportunity::class, $loaded);
    $this->assertSame(42, (int) $loaded->getRevisionId());
    $this->assertNull($loaded->getRevisionUserId());
    $this->assertNull($loaded->getRevisionLogMessage());
    $this->assertSame(1700000001, (int) $loaded->getRevisionCreationTime());
    $this->assertTrue($loaded->get('external_keys')->isEmpty());
    $provider = [
      'target_type' => 'independent_document',
      'target_id' => 11,
      'target_uuid' => '00000000-0000-4000-8000-000000000011',
    ];
    $values = [
      'organization_name' => 'Private organization label',
      'source' => 'referral',
      'next_action' => 'Review agreement',
      'next_action_at' => '2038-01-19T03:14:08',
      'expected_close_date' => '2038-01-20',
      'external_keys' => ['A-1', 'A-1', 'B-2'],
      'reference_path' => '/private/reference',
      'document' => [$provider],
      'document_revision' => 12,
      'outcome_reason' => str_repeat('Retained text. ', 100),
      'first_touch' => '{"source":"original"}',
      'content_context' => 'Private context',
      'originating_content' => [array_replace($provider, ['target_type' => 'independent_content'])],
    ];
    foreach ($values as $name => $value) {
      $loaded->set($name, $value);
    }
    $this->assertCount(0, $loaded->get('document')->validate());
    $this->assertFalse($manager->hasDefinition('independent_document'));
    $loaded->setRevisionUserId(0);
    $loaded->setRevisionLogMessage('Explicit anonymous historical author.');
    $loaded->setRevisionCreationTime(1700000010);
    $loaded->setNewRevision(TRUE);
    $loaded->save();
    $saved = (int) $loaded->getRevisionId();
    $expected = $loaded->toArray();
    $opportunity->resetCache();
    $read = $opportunity->loadRevision($saved);
    $this->assertInstanceOf(Opportunity::class, $read);
    $this->assertEquals($expected, $read->toArray());
    $this->assertSame(0, (int) $read->getRevisionUserId());
    $this->assertSame('Explicit anonymous historical author.', $read->getRevisionLogMessage());
    $previous = $opportunity->loadRevision(42);
    $this->assertInstanceOf(Opportunity::class, $previous);
    $this->assertNull($previous->getRevisionUserId());
    $this->assertNull($previous->getRevisionLogMessage());
    $this->assertTrue($previous->get('document')->isEmpty());
    foreach ([['target_type' => 'bad-type'], ['target_uuid' => ''], ['target_id' => 0]] as $invalid) {
      $read->set('document', [array_replace($provider, $invalid)]);
      $this->assertGreaterThan(0, $read->get('document')->validate()->count());
    }
    $read->set('document', [['target_type' => 'independent_document']]);
    $this->assertFalse($read->get('document')->isEmpty());
    $this->assertGreaterThan(0, $read->get('document')->validate()->count());
    $activity = $manager->getStorage('agency_activity');
    $this->assertInstanceOf(IdentityPreservingStorage::class, $activity);
    $record = $activity->load(27);
    $this->assertInstanceOf(Activity::class, $record);
    $record->set('created_by', 12);
    $record->set('created_by_uuid', '00000000-0000-4000-8000-000000000012');
    $record->set('intake_touch', '{"channel":"form"}');
    $record->set('idempotency_key', str_repeat('k', 128));
    $record->setNewRevision(TRUE);
    $record->save();
    $activity->resetCache();
    $record = $activity->load(27);
    $this->assertInstanceOf(Activity::class, $record);
    $this->assertSame(5, (int) $record->get('owner_uid')->value);
    $this->assertSame(12, (int) $record->get('created_by')->target_id);
    $this->assertSame(str_repeat('k', 128), $record->get('idempotency_key')->value);
    foreach (['agency_opportunity', 'agency_activity'] as $type) {
      $installed = $updates->getEntityType($type);
      $this->assertInstanceOf(ContentEntityTypeInterface::class, $installed);
      $this->assertSame('revision_user', $installed->getRevisionMetadataKey('revision_user'));
      $this->assertSame([], array_diff_key($fields->getFieldStorageDefinitions($type), NativePipelineFields::markings($type)));
    }
    $this->assertSame('confidential', NativePipelineFields::markings('agency_opportunity')['title']);
    $this->assertFalse($loaded->access('view'));
    $this->assertFalse($record->access('view'));
  }

  /**
   * Seeds the previous schema without invoking new business or revision hooks.
   */
  private function insertOldRow(SqlEntityStorageInterface $storage, CommercialRecord $record, string $table): void {
    $mapping = $storage->getTableMapping();
    $row = [];
    foreach ($mapping->getFieldNames($table) as $name) {
      foreach ($mapping->getColumnNames($name) as $property => $column) {
        $row[$column] = $record->get($name)->getValue()[0][$property] ?? NULL;
      }
    }
    $this->container->get('database')->insert($table)->fields($row)->execute();
  }

  /**
   * Captures the complete old scalar histories, including nulls and selection.
   */
  private function rows(): array {
    $result = [];
    foreach (['agency_opportunity', 'agency_opportunity_revision', 'agency_activity', 'agency_activity_revision'] as $table) {
      $query = $this->container->get('database')->select($table, 'r')->fields('r')->orderBy('revision_id');
      $result[$table] = array_map(static fn($row): array => (array) $row, $query->execute()->fetchAll());
    }
    return $result;
  }

}
