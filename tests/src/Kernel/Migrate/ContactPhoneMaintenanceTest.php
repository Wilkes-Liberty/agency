<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\PhoneRequirements;
use Drupal\agency_commercial_contacts\PhoneReviewGrantInterface;
use Drupal\agency_commercial_contacts\TelephoneValidationRetirement;
use Drupal\agency_commercial_contacts\UnreadablePhones;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Session\UserSession;
use Drupal\Core\Utility\UpdateException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Contact phone upkeep after the move to Telephone 2.
 *
 * Failures: a derived number overwrites a stored value or an older revision,
 * a repeat run derives twice, unreadable phones go unreported, the stale
 * Telephone Validation entry is removed while a guard fails, its settings are
 * lost, or update.php stays blocked when the stale entry is the only problem.
 *
 * @group agency
 * @group agency_phone_storage
 */
#[Group('agency')]
#[Group('agency_phone_storage')]
#[RunTestsInSeparateProcesses]
final class ContactPhoneMaintenanceTest extends MigrateKernelTestBase {

  /**
   * Prefix of every message that leaves the stale entry in place.
   */
  private const KEPT = 'Telephone Validation entry kept. ';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'agency_contact_phone_review', 'options', 'telephone',
    'address',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', [PhoneDerivation::TABLE]);
    $this->installConfig(['agency_commercial']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Only current rows gain a number, once, and unreadable ones are reported.
   */
  public function testBackfillDerivesCurrentRowsOnly(): void {
    $this->contact(1, [10 => '202 555 0100', 11 => '(202) 555-0143']);
    $this->contact(2, [21 => 'ask reception']);
    $this->contact(3, [31 => '+44 20 7946 0958'], '+442079460958');
    $this->contact(4, [41 => '']);

    $this->assertSame(self::summary(1, 1), $this->backfill());

    $database = $this->container->get('database');
    $current = $database->select('agency_commercial_contact', 'c')
      ->fields('c', ['phone__value', 'phone__e164'])
      ->condition('id', 1)
      ->execute()
      ->fetchAssoc();
    $this->assertSame(['(202) 555-0143', '+12025550143'], array_values($current));
    $revisions = $database->select('agency_commercial_contact_revision', 'r')
      ->fields('r', ['revision_id', 'phone__value', 'phone__e164'])
      ->condition('id', 1)
      ->orderBy('revision_id')
      ->execute()
      ->fetchAll();
    $this->assertSame(['202 555 0100', NULL], [$revisions[0]->phone__value, $revisions[0]->phone__e164]);
    $this->assertSame(['(202) 555-0143', '+12025550143'], [$revisions[1]->phone__value, $revisions[1]->phone__e164]);
    $this->assertSame([11 => '+12025550143'], PhoneDerivation::derived($database, 1));
    $this->assertSame([], PhoneDerivation::derived($database, 3));

    $tenant = '10000000-0000-4000-8000-000000000001';
    $this->assertSame([2], array_map('intval', UnreadablePhones::query($database, $tenant)->execute()->fetchCol()));
    $this->assertSame([], UnreadablePhones::query($database, '10000000-0000-4000-8000-000000000002')->execute()->fetchCol());
    // The status count needs no review grant; it shows counts only.
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 0]));
    $runtime = $this->requirements()->runtime()['agency_commercial_contacts_phones'];
    $this->assertSame(RequirementSeverity::Warning, $runtime['severity']);
    $this->assertSame('1 phone number needs review', (string) $runtime['value']);
    // A host grant replaces the default one.
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 1]));
    $this->assertSame($tenant, UnreadablePhones::tenant());
    $grant = $this->createStub(PhoneReviewGrantInterface::class);
    $grant->method('tenant')->willReturn(NULL);
    $this->container->set('agency_commercial_contacts.phone_review_grant', $grant);
    $this->assertNull(UnreadablePhones::tenant());

    $this->assertSame(self::summary(0, 1), $this->backfill());
    $this->assertSame(1, (int) $database->select(PhoneDerivation::TABLE)->countQuery()->execute()->fetchField());
  }

  /**
   * Large tables are processed in bounded batches.
   */
  public function testBackfillRunsInBatches(): void {
    $count = PhoneDerivation::BATCH_SIZE + 5;
    for ($id = 1; $id <= $count; $id++) {
      $this->contact($id, [$id * 10 => '+1 202 555 0143']);
    }
    $service = new PhoneDerivation($this->container->get('database'), $this->container->get('datetime.time'));
    $sandbox = [];
    $this->assertNull($service->backfill($sandbox));
    $this->assertLessThan(1, $sandbox['#finished']);
    $passes = 1;
    do {
      $summary = $service->backfill($sandbox);
      $this->assertLessThan(10, ++$passes);
    } while ($sandbox['#finished'] < 1);
    $this->assertSame(3, $passes);
    $this->assertStringStartsWith('Derived E.164 numbers for ' . $count . ' contacts.', (string) $summary);
  }

  /**
   * A contact whose current and revision rows disagree is skipped, not fatal.
   */
  public function testBackfillSkipsMismatchedContacts(): void {
    $this->contact(1, [10 => '(202) 555-0143']);
    $this->contact(2, [20 => '(202) 555-0144']);
    $this->contact(3, [30 => '(202) 555-0145']);
    // The revision row of contact 2 holds a different phone than its row.
    $database = $this->container->get('database');
    $database->update('agency_commercial_contact_revision')->fields(['phone__value' => '(202) 555-0199'])->condition('revision_id', 20)->execute();

    $summary = $this->backfill();
    $this->assertSame(self::summary(2, 0) . ' 1 contacts were skipped because their current and revision phone rows disagree; they are listed on the contact phone report.', $summary);
    $this->assertSame(['count' => 1, 'ids' => [2]], PhoneDerivation::mismatches($this->container->get('state')));
    $rows = $database->select('agency_commercial_contact', 'c')->fields('c', ['id', 'phone__e164'])->orderBy('id')->execute()->fetchAllKeyed();
    $this->assertSame([1 => '+12025550143', 2 => NULL, 3 => '+12025550145'], $rows);
    $this->assertNull($database->select('agency_commercial_contact_revision', 'r')->fields('r', ['phone__e164'])->condition('revision_id', 20)->execute()->fetchField());
    $this->assertSame([], PhoneDerivation::derived($database, 2));
    $this->assertSame([2], array_map('intval', UnreadablePhones::query($database, '10000000-0000-4000-8000-000000000001')->execute()->fetchCol()));

    // A later run starts a fresh list.
    $database->update('agency_commercial_contact_revision')->fields(['phone__value' => '(202) 555-0144'])->condition('revision_id', 20)->execute();
    $this->assertSame(self::summary(1, 0), $this->backfill());
    $this->assertSame(['count' => 0, 'ids' => []], PhoneDerivation::mismatches($this->container->get('state')));
  }

  /**
   * Exported configuration that lists the retired module gets a warning.
   */
  public function testConfigSyncWarning(): void {
    $sync = new MemoryStorage();
    $this->assertSame([], $this->requirements()->configSync(NULL));
    $this->assertSame([], $this->requirements()->configSync($sync));
    $sync->write('core.extension', ['module' => ['telephone' => 0, 'system' => 0], 'theme' => []]);
    $this->assertSame([], $this->requirements()->configSync($sync));

    $sync->write('core.extension', [
      'module' => ['telephone' => 0, 'telephone_validation' => 0, 'system' => 0],
      'theme' => [],
    ]);
    $this->staleEntry();
    $before = $this->requirements()->configSync($sync)['agency_commercial_contacts_config_sync'];
    $this->assertSame(RequirementSeverity::Warning, $before['severity']);
    $this->assertStringContainsString('Run the database updates first (drush updatedb -y), then export the configuration (drush config:export -y)', (string) $before['description']);

    $this->config('core.extension')->clear('module.telephone_validation')->save();
    $after = $this->requirements()->configSync($sync)['agency_commercial_contacts_config_sync'];
    $this->assertStringStartsWith('Telephone 2 replaced Telephone Validation, but core.extension.yml in the configuration sync directory still lists telephone_validation.', (string) $after['description']);
    $this->assertStringContainsString(' Export the configuration (drush config:export -y) and commit the changes.', (string) $after['description']);

    // A site that still has the module's code keeps it on purpose.
    $present = new PhoneRequirements(
      $this->container->get('config.factory'),
      $this->modules(['telephone_validation' => []]),
      $this->container->get('database'),
      $this->retirement(),
      $this->container->get('module_handler'),
      $this->container->get('agency.tenant_context'),
      $this->container->get('agency_commercial_contacts.phone_review'),
    );
    $this->assertSame([], $present->configSync($sync));
  }

  /**
   * Configuration that depends on the retired module keeps its entry.
   */
  public function testRetirementWaitsForDependentConfiguration(): void {
    $this->staleEntry();
    $storage = $this->container->get('config.storage');
    // Telephone's migration moves these settings, so this field is no blocker.
    $storage->write('field.storage.user.field_legacy_phone', [
      'uuid' => '20000000-0000-4000-8000-000000000001',
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => ['module' => ['telephone', 'user']],
      'id' => 'user.field_legacy_phone',
      'field_name' => 'field_legacy_phone',
      'entity_type' => 'user',
      'type' => 'telephone',
      'settings' => [],
      'module' => 'telephone',
      'locked' => FALSE,
      'cardinality' => 1,
      'translatable' => TRUE,
      'indexes' => [],
      'persist_with_no_fields' => FALSE,
      'custom_storage' => FALSE,
    ]);
    $storage->write('field.field.user.user.field_legacy_phone', [
      'uuid' => '20000000-0000-4000-8000-000000000002',
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [
        'config' => ['field.storage.user.field_legacy_phone'],
        'module' => ['telephone', 'telephone_validation'],
      ],
      'third_party_settings' => ['telephone_validation' => ['format' => 0, 'country' => ['US']]],
      'id' => 'user.user.field_legacy_phone',
      'field_name' => 'field_legacy_phone',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'Legacy phone',
      'description' => '',
      'required' => FALSE,
      'translatable' => FALSE,
      'default_value' => [],
      'default_value_callback' => '',
      'settings' => [],
      'field_type' => 'telephone',
    ]);
    $this->assertNull($this->retirement()->blocker());

    $storage->write('user.role.legacy_phone_editor', [
      'uuid' => '20000000-0000-4000-8000-000000000003',
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => ['module' => ['telephone_validation']],
      'id' => 'legacy_phone_editor',
      'label' => 'Legacy phone editor',
      'weight' => 5,
      'is_admin' => FALSE,
      'permissions' => [],
    ]);
    $this->container->get('config.factory')->reset();
    $this->assertRetirementFails($this->retirement(), 'Configuration still depends on Telephone Validation: user.role.legacy_phone_editor. Remove that dependency, then run the updates again.');

    // update.php keeps core's error and names the blocker.
    $store = $this->container->get('keyvalue')->get('post_update');
    $store->set('existing_updates', array_values(array_diff($store->get('existing_updates', []), [TelephoneValidationRetirement::POST_UPDATE])));
    $requirements = ['invalid_module' => ['title' => 'Missing module', 'severity' => RequirementSeverity::Error]];
    $this->requirements()->alterUpdate($requirements);
    $this->assertSame(RequirementSeverity::Error, $requirements['invalid_module']['severity']);
    $this->assertStringContainsString('Configuration still depends on Telephone Validation: user.role.legacy_phone_editor.', (string) $requirements['invalid_module']['description']);
  }

  /**
   * Each retirement guard leaves the entry in place and says why.
   */
  public function testRetirementGuards(): void {
    $this->assertSame('Telephone Validation entry kept. Telephone Validation is not installed.', $this->retirement()->retire());

    $this->staleEntry();
    $present = $this->modules(['telephone_validation' => []]);
    $this->assertSame(self::KEPT . 'Telephone Validation code is still present; uninstall it normally.', $this->retirement($present)->retire());

    // A stale entry that cannot go fails, so the post-update stays pending.
    $this->config('core.extension')->clear('module.telephone')->save();
    $this->assertRetirementFails($this->retirement(), 'Telephone 2 is not installed, so nothing replaces Telephone Validation.');
    $this->config('core.extension')->set('module.telephone', 0)->save();

    $this->config('core.extension')->set('module.legacy_phone_consumer', 0)->save();
    $dependent = $this->modules(['legacy_phone_consumer' => ['telephone_validation:telephone_validation']]);
    $this->assertRetirementFails($this->retirement($dependent), 'Installed modules still require Telephone Validation: legacy_phone_consumer.');

    $this->assertArrayHasKey('telephone_validation', $this->config('core.extension')->get('module'));
  }

  /**
   * Telephone's settings migration runs first, then the entry goes.
   */
  public function testRetirementMigratesSettingsThenRemovesEntry(): void {
    $this->staleEntry();
    // Telephone 2 has no schema for the retired settings, so write them as a
    // site upgraded from Telephone Validation still holds them.
    $this->container->get('config.storage')->write('telephone_validation.settings', ['format' => 2, 'country' => ['CA']]);
    $this->container->get('update.update_hook_registry')->setInstalledVersion('telephone_validation', 8201);

    $removed = 'Removed the stale Telephone Validation module entry. Telephone 2 now provides phone validation.';
    $this->assertSame($removed, $this->retirement()->retire());

    $this->assertArrayNotHasKey('telephone_validation', $this->config('core.extension')->get('module'));
    $this->assertTrue($this->config('telephone_validation.settings')->isNew());
    $this->assertSame(2, $this->config('telephone.settings')->get('format'));
    $this->assertSame(['CA'], $this->config('telephone.settings')->get('country'));
    $registry = $this->container->get('update.update_hook_registry');
    $this->assertSame($registry::SCHEMA_UNINSTALLED, $registry->getInstalledVersion('telephone_validation'));
    $this->assertSame('Telephone Validation entry kept. Telephone Validation is not installed.', $this->retirement()->retire());
  }

  /**
   * Update.php continues only when the stale entry is the sole problem.
   */
  public function testUpdateRequirementOnlyEasesTheRetiredModule(): void {
    $this->staleEntry();
    // Installing a module records its post-updates as run; an upgraded site
    // has this one pending.
    $store = $this->container->get('keyvalue')->get('post_update');
    $existing = $store->get('existing_updates', []);
    $store->set('existing_updates', array_values(array_diff($existing, [TelephoneValidationRetirement::POST_UPDATE])));
    $requirements = ['invalid_module' => ['title' => 'Missing module', 'severity' => RequirementSeverity::Error]];
    $this->requirements()->alterUpdate($requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['invalid_module']['severity']);
    $this->assertStringContainsString('drush updatedb -y', (string) $requirements['invalid_module']['description']);

    // Once the post-update has run, core's error stands.
    $store->set('existing_updates', array_merge($store->get('existing_updates', []), [TelephoneValidationRetirement::POST_UPDATE]));
    $requirements = ['invalid_module' => ['title' => 'Missing module', 'severity' => RequirementSeverity::Error]];
    $this->requirements()->alterUpdate($requirements);
    $this->assertSame(RequirementSeverity::Error, $requirements['invalid_module']['severity']);

    $store->set('existing_updates', array_values(array_diff($existing, [TelephoneValidationRetirement::POST_UPDATE])));
    $this->config('core.extension')->set('module.ghost_module', 0)->save();
    $requirements = ['invalid_module' => ['title' => 'Missing module', 'severity' => RequirementSeverity::Error]];
    $this->requirements()->alterUpdate($requirements);
    $this->assertSame(RequirementSeverity::Error, $requirements['invalid_module']['severity']);
  }

  /**
   * The admin pages live in their own module behind restricted permissions.
   */
  public function testAdminPagesRequireRestrictedPermissions(): void {
    $routes = $this->container->get('router.route_provider');
    $this->assertSame('administer agency contact phones', $routes->getRouteByName('agency_contact_phone_review.settings')->getRequirement('_permission'));
    $this->assertSame('review agency contact phones', $routes->getRouteByName('agency_contact_phone_review.report')->getRequirement('_permission'));
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['administer agency contact phones']['restrict access']);
    $this->assertTrue($permissions['review agency contact phones']['restrict access']);
  }

  /**
   * Writes one contact as a transfer would, outside entity validation.
   */
  private function contact(int $id, array $revisions, ?string $e164 = NULL): void {
    $database = $this->container->get('database');
    $current = array_key_last($revisions);
    $database->insert('agency_commercial_contact')->fields([
      'id' => $id,
      'revision_id' => $current,
      'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
      'label' => 'Contact ' . $id,
      'tenant_uuid' => '10000000-0000-4000-8000-000000000001',
      'phone__value' => $revisions[$current],
      'phone__e164' => $e164,
    ])->execute();
    foreach ($revisions as $revision => $phone) {
      $database->insert('agency_commercial_contact_revision')->fields([
        'id' => $id,
        'revision_id' => $revision,
        'phone__value' => $phone,
        'phone__e164' => $revision === $current ? $e164 : NULL,
      ])->execute();
    }
  }

  /**
   * Asserts that retirement refuses with the given reason and changes nothing.
   */
  private function assertRetirementFails(TelephoneValidationRetirement $retirement, string $reason): void {
    try {
      $retirement->retire();
      $this->fail('A stale entry that cannot be removed must fail the post-update.');
    }
    catch (UpdateException $error) {
      $this->assertSame(self::KEPT . $reason, $error->getMessage());
    }
    $this->assertArrayHasKey('telephone_validation', $this->config('core.extension')->get('module'));
  }

  /**
   * Builds the expected backfill summary.
   */
  private static function summary(int $derived, int $unreadable): string {
    return sprintf('Derived E.164 numbers for %d contacts. %d stored phones could not be read and are listed on the contact phone report.', $derived, $unreadable);
  }

  /**
   * Runs the backfill to completion.
   */
  private function backfill(): string {
    $service = new PhoneDerivation($this->container->get('database'), $this->container->get('datetime.time'), $this->container->get('state'));
    $sandbox = [];
    do {
      $summary = $service->backfill($sandbox);
    } while ($sandbox['#finished'] < 1);
    return (string) $summary;
  }

  /**
   * Lists the retired module as installed although its code is gone.
   */
  private function staleEntry(): void {
    $this->config('core.extension')->set('module.telephone_validation', 0)->save();
  }

  /**
   * Adds fake modules to the real module list.
   */
  private function modules(array $extra): ModuleExtensionList {
    $real = $this->container->get('extension.list.module');
    $list = $this->createMock(ModuleExtensionList::class);
    $list->method('exists')->willReturnCallback(fn(string $name): bool => isset($extra[$name]) || $real->exists($name));
    $list->method('get')->willReturnCallback(function (string $name) use ($extra, $real): Extension {
      if (!isset($extra[$name])) {
        return $real->get($name);
      }
      $extension = new Extension($this->root, 'module', 'core/modules/system/system.info.yml');
      $extension->info = ['dependencies' => $extra[$name]];
      return $extension;
    });
    $list->method('getPath')->willReturnCallback($real->getPath(...));
    return $list;
  }

  /**
   * Builds the retirement service.
   */
  private function retirement(?ModuleExtensionList $modules = NULL): TelephoneValidationRetirement {
    return new TelephoneValidationRetirement(
      $this->container->get('config.factory'),
      $modules ?? $this->container->get('extension.list.module'),
      $this->container->get('update.update_hook_registry'),
      $this->container->get('keyvalue'),
      $this->container->get('config.manager'),
    );
  }

  /**
   * Builds the requirement checks.
   */
  private function requirements(): PhoneRequirements {
    return new PhoneRequirements(
      $this->container->get('config.factory'),
      $this->container->get('extension.list.module'),
      $this->container->get('database'),
      $this->retirement(),
      $this->container->get('module_handler'),
      $this->container->get('agency.tenant_context'),
      $this->container->get('agency_commercial_contacts.phone_review'),
    );
  }

}
