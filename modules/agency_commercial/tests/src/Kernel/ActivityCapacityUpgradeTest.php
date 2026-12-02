<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_commercial\Kernel;

use Drupal\agency_commercial\ActivityCapacityUpgrade;
use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Utility\UpdateException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks populated activity widening through actual installed SQL storage.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ActivityCapacityUpgradeTest extends KernelTestBase {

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
   * Old history survives widening, then full source capacities round-trip.
   */
  public function testHistoryAndCapacity(): void {
    $state = $this->container->get('state');
    $state->set('agency_pipeline_storage_test.legacy_capacity', TRUE);
    $manager = $this->container->get('entity_type.manager');
    $fields = $this->container->get('entity_field.manager');
    $updates = $this->container->get('entity.definition_update_manager');
    $database = $this->container->get('database');
    $manager->clearCachedDefinitions();
    $fields->clearCachedFieldDefinitions();
    $this->installEntitySchema('user');
    $this->installEntitySchema('agency_activity');
    $storage = $manager->getStorage('agency_activity');
    $this->assertInstanceOf(IdentityPreservingStorage::class, $storage);
    $record = $storage->create([
      'uuid' => '00000000-0000-4000-8000-000000000027',
      'kind' => 'note',
      'summary' => 'Retained text',
      'occurred_at' => -1,
      'revision_created' => 1700000000,
    ]);
    $this->assertInstanceOf(Activity::class, $record);
    $record->save();
    $first = (int) $record->getRevisionId();
    foreach ([0, NULL, 2147483647] as $epoch) {
      $record->set('occurred_at', $epoch);
      $record->setNewRevision(TRUE);
      $record->save();
    }
    $last = (int) $record->getRevisionId();
    // Include an entirely empty scalar record, not just a null historical row.
    $empty = $storage->create(['uuid' => '00000000-0000-4000-8000-000000000028']);
    $empty->save();
    $rows = static function () use ($database): array {
      $result = [];
      foreach (['agency_activity', 'agency_activity_revision'] as $table) {
        $result[$table] = $database->select($table, 'a')->fields('a')->orderBy('revision_id')->execute()->fetchAll();
      }
      return $result;
    };
    $before = $rows();
    $state->set('agency_pipeline_storage_test.legacy_capacity', FALSE);
    $manager->clearCachedDefinitions();
    $fields->clearCachedFieldDefinitions();
    $upgrade = new ActivityCapacityUpgrade($updates, $manager, $fields, $database);
    $state->set('agency_pipeline_storage_test.capacity_drift', TRUE);
    $fields->clearCachedFieldDefinitions();
    try {
      $upgrade->apply();
      $this->fail('Unsigned storage drift must refuse before widening either field.');
    }
    catch (UpdateException $error) {
      $this->assertStringContainsString('capacity field', $error->getMessage());
    }
    $summary_storage = $updates->getFieldStorageDefinition('summary', 'agency_activity');
    $this->assertNotNull($summary_storage);
    $this->assertSame('string', $summary_storage->getType());
    $this->assertEquals($before, $rows());
    $state->set('agency_pipeline_storage_test.capacity_drift', FALSE);
    $fields->clearCachedFieldDefinitions();
    $upgrade->apply();
    $upgrade->apply();
    $this->assertEquals($before, $rows());
    foreach (['summary', 'occurred_at'] as $name) {
      $installed = $updates->getFieldStorageDefinition($name, 'agency_activity');
      $this->assertNotNull($installed);
      $this->assertArrayNotHasKey('column_changes_handled', $installed->getSettings());
    }
    $storage = $manager->getStorage('agency_activity');
    $this->assertInstanceOf(IdentityPreservingStorage::class, $storage);
    $storage->resetCache();
    $loaded = $storage->load($record->id());
    $this->assertInstanceOf(Activity::class, $loaded);
    $this->assertSame($last, (int) $loaded->getRevisionId());
    $old = $storage->loadRevision($first);
    $this->assertInstanceOf(Activity::class, $old);
    $this->assertSame(-1, (int) $old->get('occurred_at')->value);
    $summary = str_repeat('Résumé and retained notes. ', 200);
    foreach ([-62135596800, 2147483648, 253402300799] as $epoch) {
      $loaded->set('summary', $summary);
      $loaded->set('occurred_at', $epoch);
      $this->assertCount(0, $loaded->get('summary')->validate());
      $this->assertCount(0, $loaded->get('occurred_at')->validate());
      $loaded->setNewRevision(TRUE);
      $loaded->save();
      $revision = $storage->loadRevision($loaded->getRevisionId());
      $this->assertInstanceOf(Activity::class, $revision);
      $this->assertSame($summary, $revision->get('summary')->value);
      $this->assertSame($epoch, (int) $revision->get('occurred_at')->value);
    }
    foreach ([-62135596801, 253402300800] as $epoch) {
      $loaded->set('occurred_at', $epoch);
      $this->assertGreaterThan(0, $loaded->get('occurred_at')->validate()->count());
    }
    $this->assertFalse($loaded->access('view'));
  }

  /**
   * Entirely null fields exercise core's separate drop/recreate update path.
   */
  public function testAllNullFields(): void {
    $state = $this->container->get('state');
    $state->set('agency_pipeline_storage_test.legacy_capacity', TRUE);
    $manager = $this->container->get('entity_type.manager');
    $fields = $this->container->get('entity_field.manager');
    $updates = $this->container->get('entity.definition_update_manager');
    $database = $this->container->get('database');
    $manager->clearCachedDefinitions();
    $fields->clearCachedFieldDefinitions();
    $this->installEntitySchema('user');
    $this->installEntitySchema('agency_activity');
    $storage = $manager->getStorage('agency_activity');
    $record = $storage->create(['uuid' => '00000000-0000-4000-8000-000000000029']);
    $record->save();
    $before = [];
    foreach (['agency_activity', 'agency_activity_revision'] as $table) {
      $before[$table] = $database->select($table, 'a')->fields('a')->execute()->fetchAll();
    }
    $state->set('agency_pipeline_storage_test.legacy_capacity', FALSE);
    $manager->clearCachedDefinitions();
    $fields->clearCachedFieldDefinitions();
    $upgrade = new ActivityCapacityUpgrade($updates, $manager, $fields, $database);
    $upgrade->apply();
    $upgrade->apply();
    foreach ($before as $table => $rows) {
      $this->assertEquals($rows, $database->select($table, 'a')->fields('a')->execute()->fetchAll());
    }
    foreach (['summary', 'occurred_at'] as $name) {
      $installed = $updates->getFieldStorageDefinition($name, 'agency_activity');
      $this->assertNotNull($installed);
      $this->assertArrayNotHasKey('column_changes_handled', $installed->getSettings());
    }
    $record = $manager->getStorage('agency_activity')->load($record->id());
    $this->assertInstanceOf(Activity::class, $record);
    $record->set('summary', str_repeat('Long retained text ', 100));
    $record->set('occurred_at', 253402300799);
    $record->save();
  }

}
