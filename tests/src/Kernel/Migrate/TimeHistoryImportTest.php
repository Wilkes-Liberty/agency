<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_engagement\Migration\TimeHistoryImporter;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\Core\Entity\EntityStorageException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exact retained revisions require a live, generation-bound import witness.
 *
 * The synthetic fence proves importer composition, not host writer coverage.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class TimeHistoryImportTest extends MigrateKernelTestBase {

  /**
   * Missing import support currently refuses a legitimate retained history.
   */
  public function testRetainedHistoryAndOrdinaryRestoreBoundary(): void {
    $this->enableModules(['agency_engagement']);
    $this->installEntitySchema('agency_engagement');
    $db = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('agency_engagement');
    $values = [
      'id' => 61,
      'uuid' => '11111111-1111-4111-8111-111111111161',
      'tenant_uuid' => '11111111-1111-4111-8111-111111111100',
      'created' => 100,
      'changed' => 101,
      'status' => 'active',
      'title' => 'Retained original',
      'revision_id' => 91,
      'revision_user' => (int) $this->author->id(),
      'revision_created' => 101,
      'revision_default' => TRUE,
      'revision_log_message' => 'Original retained revision',
    ];
    $old = $storage->create($values);
    $old->enforceIsNew(FALSE);
    $old->isDefaultRevision(FALSE);
    $current = $storage->create(array_replace($values, [
      'revision_id' => 97,
      'title' => 'Retained correction',
      'changed' => 103,
      'revision_created' => 103,
      'revision_log_message' => 'Correction retained without command replay',
    ]));
    $current->enforceIsNew(FALSE);
    $current->isDefaultRevision(TRUE);
    $snapshot = RevisionHistorySnapshot::capture($current, [$old, $current]);
    $authority = $this->container->get('agency_migrate.authority');
    $authority->register('engagement', 'Synthetic retained history qualification');
    $authority->transition('engagement', 'shadow', 'Synthetic retained history qualification');
    $importer = new TimeHistoryImporter($db, $manager, $this->container->get('agency_migrate.identity_writer'), $authority);
    try {
      $importer->import($snapshot, 3);
      $this->fail('Import without a live cutover fence must refuse.');
    }
    catch (\RuntimeException $error) {
      $this->assertNotSame('', $error->getMessage());
    }
    $authority->withTransitionFence('engagement', 'agency', 'Synthetic retained history qualification', FALSE, function () use ($importer, $snapshot): void {
      $this->assertSame(61, (int) $importer->import($snapshot, 3)->id());
      $this->assertSame(61, (int) $importer->import($snapshot, 3)->id());
    });
    $this->assertSame($snapshot, $this->container->get('agency_migrate.identity_writer')->captureHistory($storage->load(61)));
    $this->assertSame('Retained original', $storage->loadRevision(91)->get('title')->value);
    $this->assertSame('shadow', $authority->get('engagement'));
    if ($db->driver() === 'pgsql') {
      foreach (['agency_engagement' => ['id', 61], 'agency_engagement_revision' => ['revision_id', 97]] as $table => [$column, $minimum]) {
        $allocated = $db->query('SELECT pg_sequence_last_value(pg_get_serial_sequence(:table, :column)::regclass)', [
          ':table' => $db->getPrefix() . $table,
          ':column' => $column,
        ])->fetchField();
        $this->assertGreaterThanOrEqual($minimum, (int) $allocated);
      }
    }
    // Malformed layouts and conflicting retained bytes must leave all current
    // and historical rows unchanged, even within an otherwise valid fence.
    $conflict = $snapshot;
    $language = $conflict['revisions'][1]['langcode'];
    $conflict['revisions'][1]['fields']['title'][$language][0]['value'] = 'Unapproved rewrite';
    $unmapped = $snapshot;
    $unmapped['revisions'][1]['fields']['unknown_source_property'] = [$language => []];
    foreach ([$conflict, $unmapped] as $invalid) {
      try {
        $authority->withTransitionFence('engagement', 'agency', 'Synthetic conflict refusal', FALSE,
          fn() => $importer->import($invalid, 3));
        $this->fail('Conflicting or unmapped retained history must refuse.');
      }
      catch (\RuntimeException $error) {
        $this->assertNotSame('', $error->getMessage());
      }
      $storage->resetCache();
      $this->assertSame($snapshot, $this->container->get('agency_migrate.identity_writer')->captureHistory($storage->load(61)));
    }
    $edited = $storage->load(61);
    $edited->set('title', 'Unpermitted ordinary save');
    $refused = FALSE;
    try {
      $edited->save();
    }
    catch (EntityStorageException) {
      $refused = TRUE;
    }
    $this->assertTrue($refused);
    $storage->resetCache();
    $this->assertSame('Retained correction', $storage->load(61)->get('title')->value);
    try {
      $storage->restore($current);
      $this->fail('Import must not leave an ordinary restore permit behind.');
    }
    catch (\LogicException $error) {
      $this->assertNotSame('', $error->getMessage());
    }
  }

}
