<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ContactMigration\TelephoneStorageUpgrade;
use Drupal\agency_commercial\ContactMigration\TelephoneValidationRetirement;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Upgrade from Telephone Validation to Telephone 2.x on an installed site.
 *
 * Failures: the e164 column is never added to a contact base field, stored
 * phone values change, the definition stays pending, a repeat run fails,
 * E.164 validation refuses preserved source values, and the stale
 * telephone_validation entry blocks updates or is removed while its code
 * still exists.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class TelephoneStorageUpgradeTest extends KernelTestBase {

  use LegacyTelephoneStorageTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'entity_test', 'telephone', 'address',
    'agency', 'agency_commercial', 'agency_contact_fields_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $this->installConfig(['system', 'user', 'address']);
  }

  /**
   * A pre-2.x phone base field gains e164 without changing stored values.
   */
  public function testPhoneStorageGainsE164AndKeepsValues(): void {
    $columns = $this->revertToLegacyPhoneStorage('entity_test_rev');
    $this->assertNotEmpty($columns);
    $database = $this->container->get('database');
    $database->insert('entity_test_rev')->fields([
      'id' => 7,
      'revision_id' => 12,
      'uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
      'type' => 'entity_test_rev',
      'langcode' => 'en',
      'phone__value' => ' +1 202 555 0101 ',
    ])->execute();
    $history = [10 => NULL, 11 => '555-0100', 12 => ' +1 202 555 0101 '];
    foreach ($history as $revision => $phone) {
      $database->insert('entity_test_rev_revision')->fields([
        'id' => 7,
        'revision_id' => $revision,
        'langcode' => 'en',
        'phone__value' => $phone,
      ])->execute();
    }
    $manager = $this->container->get('entity.definition_update_manager');
    $this->assertArrayHasKey('entity_test_rev', $manager->getChangeList());

    $this->assertSame('Added telephone columns to entity_test_rev.phone and filled 2 rows.', $this->runUpgrade());

    $this->assertArrayNotHasKey('entity_test_rev', $manager->getChangeList());
    $schema = $database->schema();
    foreach ($columns as $table => $indexes) {
      $this->assertTrue($schema->fieldExists($table, 'phone__e164'));
      foreach ($indexes as $index) {
        $this->assertTrue($schema->indexExists($table, $index));
      }
    }
    $this->assertSame(
      ['phone__value' => ' +1 202 555 0101 ', 'phone__e164' => '+12025550101'],
      $database->select('entity_test_rev', 'c')->fields('c', ['phone__value', 'phone__e164'])->execute()->fetchAssoc(),
    );
    $revisions = $database->select('entity_test_rev_revision', 'r')
      ->fields('r', ['revision_id', 'phone__value', 'phone__e164'])
      ->orderBy('revision_id')
      ->execute()
      ->fetchAllAssoc('revision_id', FetchAs::Associative);
    $this->assertSame($history, array_map(fn(array $row) => $row['phone__value'], $revisions));
    $this->assertNull($revisions[10]['phone__e164']);
    $this->assertNull($revisions[11]['phone__e164']);
    $this->assertSame('+12025550101', $revisions[12]['phone__e164']);

    // A repeat run is a no-op.
    $this->assertSame('No telephone storage change for entity_test_rev.phone.', $this->runUpgrade());
  }

  /**
   * Preserved source formats still validate, as before Telephone 2.x.
   */
  public function testPreservedSourcePhonesStillValidate(): void {
    foreach (['555-0100', ' +1 202 555 0101 ', 'ext. 12'] as $phone) {
      $entity = EntityTestRev::create(['phone' => $phone]);
      $this->assertCount(0, $entity->get('phone')->validate(), $phone);
    }
  }

  /**
   * The stale entry goes only when its code is gone and Telephone 2.x is in.
   */
  public function testStaleTelephoneValidationEntryIsRetired(): void {
    $extension = $this->config('core.extension');
    $this->assertFalse($this->retirement()->retire());
    $this->container->get('config.factory')->getEditable('core.extension')->set('module.telephone_validation', 0)->save();
    $this->container->get('update.update_hook_registry')->setInstalledVersion('telephone_validation', 8001);

    $this->assertTrue($this->retirement()->retire());
    $this->assertSame($extension->get('module'), $this->config('core.extension')->get('module'));
    $this->assertSame(
      $this->container->get('update.update_hook_registry')::SCHEMA_UNINSTALLED,
      $this->container->get('update.update_hook_registry')->getInstalledVersion('telephone_validation'),
    );
    $this->assertFalse($this->retirement()->retire());
  }

  /**
   * Runs the upgrade batch to completion.
   */
  private function runUpgrade(): ?string {
    $upgrade = new TelephoneStorageUpgrade(
      $this->container->get('entity.definition_update_manager'),
      $this->container->get('entity_type.manager'),
      $this->container->get('entity_field.manager'),
      $this->container->get('database'),
      $this->container->get('entity.last_installed_schema.repository'),
      $this->container->get('typed_data_manager'),
    );
    $sandbox = [];
    $passes = 0;
    do {
      $summary = $upgrade->apply('entity_test_rev', 'phone', $sandbox);
      $this->assertLessThan(20, ++$passes);
    } while (($sandbox['#finished'] ?? 1) < 1);
    return $summary;
  }

  /**
   * Builds the retirement service from the container.
   */
  private function retirement(): TelephoneValidationRetirement {
    return new TelephoneValidationRetirement(
      $this->container->get('config.factory'),
      $this->container->get('extension.list.module'),
      $this->container->get('update.update_hook_registry'),
    );
  }

}
