<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\Tests\agency\Kernel\LegacyTelephoneStorageTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The contact update moves an installed site to Telephone 2.x storage.
 *
 * Failures: the update does not reach the shared-identity contact storage,
 * leaves the phone definition pending, keeps the stale telephone_validation
 * entry that stops update.php, or fails when run again.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ContactPhoneTelephoneUpdateTest extends MigrateKernelTestBase {

  use LegacyTelephoneStorageTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'address',
  ];

  /**
   * The update hook clears the stale entry and adds the e164 column.
   */
  public function testUpdateMovesContactPhoneToTelephoneTwo(): void {
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $indexes = $this->revertToLegacyPhoneStorage('agency_commercial_contact');
    $this->assertNotEmpty($indexes);
    $this->container->get('config.factory')->getEditable('core.extension')->set('module.telephone_validation', 0)->save();
    $manager = $this->container->get('entity.definition_update_manager');
    $this->assertArrayHasKey('agency_commercial_contact', $manager->getChangeList());

    $summary = $this->runUpdate();
    $this->assertSame('Added telephone columns to agency_commercial_contact.phone and filled 0 rows. Removed the stale Telephone Validation module entry.', $summary);
    $this->assertArrayNotHasKey('telephone_validation', $this->config('core.extension')->get('module'));
    $this->assertArrayNotHasKey('agency_commercial_contact', $manager->getChangeList());
    $schema = $this->container->get('database')->schema();
    foreach ($indexes as $table => $names) {
      $this->assertTrue($schema->fieldExists($table, 'phone__e164'));
      foreach ($names as $name) {
        $this->assertTrue($schema->indexExists($table, $name));
      }
    }

    $this->assertSame('No telephone storage change for agency_commercial_contact.phone.', $this->runUpdate());
  }

  /**
   * Runs the update hook batch to completion.
   */
  private function runUpdate(): ?string {
    $this->container->get('module_handler')->loadInclude('agency_commercial_contacts', 'install');
    $sandbox = [];
    $passes = 0;
    do {
      $summary = agency_commercial_contacts_update_10002($sandbox);
      $this->assertLessThan(20, ++$passes);
    } while (($sandbox['#finished'] ?? 1) < 1);
    return $summary;
  }

}
