<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Functional\Update;

use Drupal\FunctionalTests\Update\UpdatePathTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Updates a site on Telephone 1 and Telephone Validation through update.php.
 *
 * Failures: update.php stops on the stale Telephone Validation entry, the
 * entry or its settings survive, a stored phone changes, a readable phone is
 * left without its E.164 number, or exported configuration that still lists
 * the module goes unreported.
 *
 * The fixture and the script that builds it are in tests/fixtures/update.
 *
 * @group agency
 * @group agency_update_path
 */
#[Group('agency')]
#[Group('agency_update_path')]
#[RunTestsInSeparateProcesses]
final class TelephoneOneUpgradePathTest extends UpdatePathTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setDatabaseDumpFiles(): void {
    $this->databaseDumpFiles = [dirname(__DIR__, 3) . '/fixtures/update/telephone-1-contacts.php.gz'];
  }

  /**
   * All updates run from update.php and keep every stored phone.
   */
  public function testTelephoneOneSiteUpdates(): void {
    $database = $this->container->get('database');
    $before = $this->phones();
    $this->assertTrue($database->schema()->fieldExists('agency_commercial_contact', 'phone'));
    // The site deploys exported configuration that still lists the module.
    $sync = $this->container->get('config.storage.sync');
    $sync->write('core.extension', $this->config('core.extension')->get());

    $this->writeSettings([
      'settings' => [
        'update_free_access' => (object) ['value' => TRUE, 'required' => TRUE],
      ],
    ]);
    $this->drupalGet($this->updateUrl);
    $this->assertSession()->pageTextNotContains('Errors found');
    $this->assertSession()->pageTextContains('Warnings found');
    $this->assertSession()->pageTextContains('Agency Commercial Contacts removes the stale entry when these updates run.');
    $this->assertSession()->pageTextContains('Run the database updates first (drush updatedb -y), then export the configuration (drush config:export -y)');
    // Continue past the warnings, as the page's link does; the session keeps
    // that choice for the rest of the run.
    $this->drupalGet($this->updateUrl, ['query' => ['continue' => 1]]);
    $this->assertSession()->pageTextNotContains('Warnings found');
    $this->runUpdates();

    // The stale entry and its settings are gone; Telephone holds the policy.
    $this->assertArrayNotHasKey('telephone_validation', $this->config('core.extension')->get('module'));
    $this->assertTrue($this->config('telephone_validation.settings')->isNew());
    $this->assertSame(1, $this->config('telephone.settings')->get('format'));
    $this->assertSame(['US', 'CA'], $this->config('telephone.settings')->get('country'));
    $field = $this->config('field.field.user.user.field_phone');
    $this->assertSame(1, $field->get('settings.format'));
    $this->assertSame(['US', 'CA'], $field->get('settings.country'));
    $this->assertNull($field->get('third_party_settings.telephone_validation'));
    $this->assertNotContains('telephone_validation', $field->get('dependencies.module'));
    $policy = $this->config('agency_commercial.phone');
    $this->assertSame('', $policy->get('default_region'));
    $this->assertTrue($policy->get('validate_changed_input'));

    // Stored values are unchanged in every revision; readable current phones
    // gained their E.164 number and nothing else did.
    $schema = $database->schema();
    foreach (['agency_commercial_contact', 'agency_commercial_contact_revision'] as $table) {
      $this->assertFalse($schema->fieldExists($table, 'phone'), $table);
      $this->assertTrue($schema->fieldExists($table, 'phone__e164'), $table);
    }
    $after = $this->phones();
    $this->assertSame(array_map(static fn(array $row): ?string => $row['value'], $before), array_map(static fn(array $row): ?string => $row['value'], $after));
    $this->assertSame([
      1 => NULL,
      2 => '+12025550143',
      3 => NULL,
      4 => NULL,
      5 => '+442079460958',
      6 => NULL,
    ], array_map(static fn(array $row): ?string => $row['e164'], $after));

    // The status report names the export step and no longer reports the
    // missing module.
    $this->drupalLogin($this->rootUser);
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Exported configuration lists Telephone Validation');
    $this->assertSession()->pageTextContains('Export the configuration (drush config:export -y) and commit the changes.');
    $this->assertSession()->pageTextNotContains('Missing or invalid module');

    // After the export the warning clears.
    $exported = $sync->read('core.extension');
    unset($exported['module']['telephone_validation']);
    $sync->write('core.extension', $exported);
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextNotContains('Exported configuration lists Telephone Validation');
  }

  /**
   * Returns stored phones keyed by contact revision.
   *
   * @return array<int, array{value: ?string, e164: ?string}>
   *   The stored value and normalized number of every revision.
   */
  private function phones(): array {
    $database = $this->container->get('database');
    $converted = $database->schema()->fieldExists('agency_commercial_contact_revision', 'phone__value');
    $query = $database->select('agency_commercial_contact_revision', 'r')->fields('r', ['revision_id']);
    $query->addField('r', $converted ? 'phone__value' : 'phone', 'value');
    if ($converted) {
      $query->addField('r', 'phone__e164', 'e164');
    }
    $phones = [];
    foreach ($query->orderBy('revision_id')->execute() as $row) {
      $phones[(int) $row->revision_id] = ['value' => $row->value, 'e164' => $row->e164 ?? NULL];
    }
    return $phones;
  }

}
