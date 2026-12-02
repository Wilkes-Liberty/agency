<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_commercial\Kernel;

use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\CommercialCustodySchema;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves the submodule installs, registers types and uninstalls empty.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialInstallTest extends CommercialKernelTestBase {

  /**
   * An installed upgrade preserves history and ordered mixed-root identities.
   */
  public function testMixedContactUpgradePreservesHistory(): void {
    $this->enableModules(['agency_pipeline_storage_test']);
    $this->container->set('agency_commercial.pipeline_write_guard', new PipelineStorageFixtureGuard());
    $updates = $this->container->get('entity.definition_update_manager');
    $fields = $this->container->get('entity_field.manager');
    $manager = $this->container->get('entity_type.manager');
    $state = $this->container->get('state');
    // Only the empty synthetic installation loses its new field. Subsequent
    // records are created using the previously shipped installed definition.
    $state->set('agency_pipeline_storage_test.legacy', TRUE);
    $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('contact', 'agency_opportunity'));
    $fields->clearCachedFieldDefinitions();
    $manager->clearCachedDefinitions();
    $opportunity = $this->createOpportunity(['amount' => '12.34']);
    $this->assertFalse($opportunity->hasField('contact'));
    $opportunity->save();
    $first = (int) $opportunity->getRevisionId();
    $opportunity->setNewRevision(TRUE);
    $opportunity->set('title', 'Second historical title');
    $opportunity->save();
    $second = (int) $opportunity->getRevisionId();
    $database = $this->container->get('database');
    $rows = static function () use ($database): array {
      return [
        $database->select('agency_opportunity', 'o')->fields('o')->orderBy('id')->execute()->fetchAll(),
        $database->select('agency_opportunity_revision', 'r')->fields('r')->orderBy('revision_id')->execute()->fetchAll(),
      ];
    };
    $before = $rows();
    $state->set('agency_pipeline_storage_test.legacy', FALSE);
    $fields->clearCachedFieldDefinitions();
    $manager->clearCachedDefinitions();
    $this->container->get('module_handler')->loadInclude('agency_commercial', 'install');
    agency_commercial_update_10001();
    agency_commercial_update_10001();
    $this->assertEquals($before, $rows());
    $storage = $manager->getStorage('agency_opportunity');
    $this->assertInstanceOf(IdentityPreservingStorage::class, $storage);
    $storage->resetCache();
    $loaded = $storage->load($opportunity->id());
    $this->assertInstanceOf(Opportunity::class, $loaded);
    $this->assertSame($second, (int) $loaded->getRevisionId());
    $this->assertTrue($loaded->get('contact')->isEmpty());
    $historical = $storage->loadRevision($first);
    $this->assertInstanceOf(Opportunity::class, $historical);
    $this->assertSame('Synthetic opportunity', $historical->get('title')->value);
    $person = ['kind' => 'person', 'target_id' => 7, 'target_uuid' => '00000000-0000-4000-8000-000000000007'];
    $organization = [
      'kind' => 'organization',
      'target_id' => 7,
      'target_uuid' => '00000000-0000-4000-8000-000000000017',
    ];
    $contacts = [$organization, $person, $organization];
    $loaded->set('contact', $contacts);
    $this->assertCount(0, $loaded->get('contact')->validate());
    $loaded->setNewRevision(TRUE);
    $loaded->save();
    $linked = (int) $loaded->getRevisionId();
    $storage->resetCache();
    $loaded = $storage->load($loaded->id());
    $this->assertInstanceOf(Opportunity::class, $loaded);
    $this->assertEquals($contacts, $loaded->get('contact')->getValue());
    $loaded->set('contact', [$person, $organization]);
    $loaded->setNewRevision(TRUE);
    $loaded->save();
    $storage->resetCache();
    $historical = $storage->loadRevision($linked);
    $this->assertInstanceOf(Opportunity::class, $historical);
    $this->assertEquals($contacts, $historical->get('contact')->getValue());
    $current = $storage->load($loaded->id());
    $this->assertInstanceOf(Opportunity::class, $current);
    $this->assertEquals([$person, $organization], $current->get('contact')->getValue());
    $historical = $storage->loadRevision($second);
    $this->assertInstanceOf(Opportunity::class, $historical);
    $this->assertTrue($historical->get('contact')->isEmpty());
    $this->assertFalse($loaded->access('view'));
    foreach ([
      ['kind' => 'person'],
      ['target_id' => 7],
      ['target_uuid' => $person['target_uuid']],
      ['kind' => 'user'] + $person,
      ['kind' => ''] + $person,
      ['target_id' => 0] + $person,
      ['target_id' => -1] + $person,
      ['target_uuid' => 'invalid'] + $person,
      ['target_uuid' => ''] + $person,
    ] as $invalid) {
      $loaded->set('contact', [$invalid]);
      $this->assertFalse($loaded->get('contact')->isEmpty());
      $this->assertGreaterThan(0, $loaded->get('contact')->validate()->count());
    }
  }

  /**
   * Enabling the module registers both types and creates their tables.
   */
  public function testInstallRegistersEntityTypes(): void {
    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('agency'));
    $this->assertTrue($handler->moduleExists('agency_commercial'));
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertArrayHasKey('agency_opportunity', $definitions);
    $this->assertArrayHasKey('agency_activity', $definitions);
    $this->assertTrue($definitions['agency_opportunity']->isInternal());
    $this->assertTrue($definitions['agency_activity']->isInternal());
    $this->assertTrue($definitions['agency_opportunity']->isRevisionable());
    $this->assertTrue($definitions['agency_activity']->isRevisionable());
    $schema = $this->container->get('database')->schema();
    $this->assertTrue($schema->tableExists('agency_opportunity'));
    $this->assertTrue($schema->tableExists('agency_opportunity_revision'));
    $this->assertTrue($schema->tableExists('agency_activity'));
    $this->assertTrue($schema->tableExists('agency_activity_revision'));
    // Upgrade an earlier installation without inventing historical receipts.
    $this->assertTrue($schema->tableExists('agency_activity_request'));
    $schema->dropTable('agency_activity_request');
    $handler->loadInclude('agency_commercial', 'install');
    agency_commercial_update_10004();
    $database = $this->container->get('database');
    $this->assertSame(0, (int) $database->select('agency_activity_request')->countQuery()->execute()->fetchField());
    $row = ['request_key' => str_repeat('a', 64), 'input_hash' => str_repeat('b', 64), 'activity_id' => 7];
    $database->insert('agency_activity_request')->fields($row)->execute();
    agency_commercial_update_10004();
    $this->assertEquals((object) $row, $database->select('agency_activity_request', 'r')->fields('r')->execute()->fetchObject());
    // An older install receives empty custody; retries retain actual records.
    foreach (CommercialCustodySchema::tables() as $table => $definition) {
      $this->assertTrue($schema->tableExists($table));
      $schema->dropTable($table);
    }
    agency_commercial_update_10005();
    $retained = [];
    foreach (CommercialCustodySchema::tables() as $table => $definition) {
      $this->assertSame(0, (int) $database->select($table)->countQuery()->execute()->fetchField());
      $values = [];
      foreach ($definition['fields'] as $name => $field) {
        if ($field['type'] === 'serial' || empty($field['not null'])) {
          continue;
        }
        $values[$name] = $field['default'] ?? ($field['type'] === 'int' ? 1 : 'upgrade');
      }
      $database->insert($table)->fields($values)->execute();
      $retained[$table] = $database->select($table, 'r')->fields('r')->execute()->fetchAll();
    }
    agency_commercial_update_10005();
    foreach ($retained as $table => $values) {
      $this->assertEquals($values, $database->select($table, 'r')->fields('r')->execute()->fetchAll());
    }
  }

  /**
   * An empty install can be removed and leaves no commercial types.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_commercial']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('agency_commercial'));
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertArrayNotHasKey('agency_opportunity', $definitions);
    $this->assertArrayNotHasKey('agency_activity', $definitions);
  }

}
