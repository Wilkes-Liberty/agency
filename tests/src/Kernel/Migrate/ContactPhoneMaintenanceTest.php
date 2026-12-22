<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\PhoneRequirements;
use Drupal\agency_commercial_contacts\PhoneReviewGrantInterface;
use Drupal\agency_commercial_contacts\TelephoneValidationRetirement;
use Drupal\agency_commercial_contacts\UnreadablePhones;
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
    $service = new PhoneDerivation($this->container->get('database'), $this->container->get('datetime.time'));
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
