<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Form\InstallationTenantForm;
use Drupal\agency\Tenant\TenantContextInterface;
use Drupal\agency_commercial_contacts\ContactEditLinkResolverInterface;
use Drupal\agency_commercial_contacts\ContactStorageSchema;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\PhoneReviewGrantInterface;
use Drupal\agency_commercial_contacts\PhoneSweep;
use Drupal\agency_commercial_contacts\UnreadablePhones;
use Drupal\agency_contact_phone_review\Controller\PhoneExportController;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\UserSession;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Installation tenant, contact edit links and review list exports.
 *
 * Failures: a tenant is guessed when records name several, a configured value
 * that is not a UUID is accepted, the export reaches rows the report would
 * not show or runs without the tenant grant, or a spreadsheet runs a stored
 * value as a formula.
 *
 * @group agency
 * @group agency_phone_storage
 */
#[Group('agency')]
#[Group('agency_phone_storage')]
#[RunTestsInSeparateProcesses]
final class ContactPhoneReviewToolsTest extends MigrateKernelTestBase {

  private const TENANT = '10000000-0000-4000-8000-000000000001';

  private const OTHER = '10000000-0000-4000-8000-000000000002';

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
   * The tenant is configured, or the only one recorded, or unknown.
   */
  public function testInstallationTenantResolution(): void {
    $context = $this->container->get('agency.tenant_context');
    $this->assertInstanceOf(TenantContextInterface::class, $context);
    $this->assertSame([NULL, TenantContextInterface::NO_TENANT], [$context->tenant(), $context->resolution()]);

    $this->contact(1, self::TENANT, '+1 202 555 0100', '+12025550100');
    $this->contact(2, self::TENANT, 'ask reception');
    $this->assertSame([self::TENANT, TenantContextInterface::ONLY_TENANT], [$context->tenant(), $context->resolution()]);

    // A second tenant makes the installation ambiguous: fail closed.
    $this->contact(3, self::OTHER, '+1 202 555 0101', '+12025550101');
    $this->assertSame([NULL, TenantContextInterface::AMBIGUOUS], [$context->tenant(), $context->resolution()]);

    // Configured UUIDs match stored lowercase ones on every database.
    $this->config('agency.settings')->set('installation_tenant', strtoupper(self::OTHER))->save();
    $this->assertSame([self::OTHER, TenantContextInterface::CONFIGURED], [$context->tenant(), $context->resolution()]);

    // The setting is optional, and only a UUID is valid.
    $typed = $this->container->get('config.typed');
    foreach (['not-a-tenant' => 1, self::TENANT => 0] as $value => $count) {
      $violations = $typed->createFromNameAndData('agency.settings', ['installation_tenant' => $value])->validate();
      $paths = array_filter(iterator_to_array($violations), fn($violation): bool => $violation->getPropertyPath() === 'installation_tenant');
      $this->assertCount($count, $paths, $value);
    }
    $violations = $typed->createFromNameAndData('agency.settings', [])->validate();
    $this->assertSame([], array_filter(iterator_to_array($violations), fn($violation): bool => $violation->getPropertyPath() === 'installation_tenant'));

    // The form validates and saves only this setting.
    $forms = $this->container->get('form_builder');
    $inputs = [
      'not-a-tenant' => strtoupper(self::OTHER),
      ' ' . strtoupper(self::TENANT) . ' ' => self::TENANT,
      '' => NULL,
    ];
    foreach ($inputs as $input => $stored) {
      $state = (new FormState())->setValues(['installation_tenant' => $input]);
      $forms->submitForm(InstallationTenantForm::class, $state);
      $this->assertSame($input === 'not-a-tenant', $state->getErrors() !== [], $input);
      $this->assertSame($stored, $this->config('agency.settings')->get('installation_tenant'), $input);
    }

    $routes = $this->container->get('router.route_provider');
    $this->assertSame('administer agency installation tenant', $routes->getRouteByName('agency.installation_tenant')->getRequirement('_permission'));
    $this->assertTrue($this->container->get('user.permissions')->getPermissions()['administer agency installation tenant']['restrict access']);
  }

  /**
   * Exports list the report's rows, need the grant and never run formulas.
   */
  public function testExportsMatchTheReport(): void {
    $this->contact(1, self::TENANT, '=HYPERLINK("x")');
    $this->contact(2, self::TENANT, '+1 555');
    $this->contact(3, self::TENANT, '+1 202 555 0100', '+12025550100');
    $this->contact(4, self::OTHER, 'other tenant');

    $links = $this->container->get('agency_commercial_contacts.contact_edit_link');
    $this->assertInstanceOf(ContactEditLinkResolverInterface::class, $links);
    $this->assertNull($links->editUrl('00000000-0000-4000-8000-000000000001', self::TENANT, new UserSession(['uid' => 1])));

    // Records name two tenants, so permission alone grants nothing.
    $account = new UserSession(['uid' => 1]);
    $this->container->get('current_user')->setAccount($account);
    $access = $this->container->get('access_manager');
    $this->assertFalse($access->checkNamedRoute('agency_contact_phone_review.export', ['format' => 'csv'], $account));
    try {
      PhoneExportController::create($this->container)->export('csv');
      $this->fail('An export without a tenant grant must be refused.');
    }
    catch (AccessDeniedHttpException) {
    }

    $grant = $this->createStub(PhoneReviewGrantInterface::class);
    $grant->method('tenant')->willReturn(self::TENANT);
    $this->container->set('agency_commercial_contacts.phone_review_grant', $grant);
    $this->assertTrue($access->checkNamedRoute('agency_contact_phone_review.export', ['format' => 'csv'], $account));
    $this->assertFalse($access->checkNamedRoute('agency_contact_phone_review.export', ['format' => 'csv'], new UserSession(['uid' => 7])));

    $csv = $this->download('csv');
    $this->assertSame([
      'contact_uuid,phone_as_stored',
      '00000000-0000-4000-8000-000000000001,"\'=HYPERLINK(""x"")"',
      '00000000-0000-4000-8000-000000000002,"\'+1 555"',
      '',
    ], explode("\n", $csv));

    $json = json_decode($this->download('json'), TRUE, 8, JSON_THROW_ON_ERROR);
    $this->assertSame([
      'tenant_uuid' => self::TENANT,
      'contacts' => [
        ['contact_uuid' => '00000000-0000-4000-8000-000000000001', 'phone_as_stored' => '=HYPERLINK("x")'],
        ['contact_uuid' => '00000000-0000-4000-8000-000000000002', 'phone_as_stored' => '+1 555'],
      ],
      'count' => 2,
    ], $json);
  }

  /**
   * The default grant and the status count work for the installation tenant.
   */
  public function testReviewWorksOutOfTheBox(): void {
    $requirements = fn(): array => agency_commercial_contacts_phone_requirements()->runtime()['agency_commercial_contacts_phones'];
    $this->container->get('module_handler')->loadInclude('agency_commercial_contacts', 'module');

    $row = $requirements();
    $this->assertSame('No contacts yet', (string) $row['value']);
    $this->assertSame(RequirementSeverity::OK, $row['severity']);

    $this->contact(1, self::TENANT, 'ask reception');
    $this->contact(2, self::TENANT, '(202) 555-0143');
    $this->contact(3, self::TENANT, '+1 202 555 0100', '+12025550100');

    // A permission holder gets the installation tenant with no host code.
    $reviewer = new UserSession(['uid' => 7, 'roles' => ['authenticated', 'reviewer']]);
    Role::create(['id' => 'reviewer', 'label' => 'Reviewer', 'permissions' => ['review agency contact phones']])->save();
    $this->container->get('current_user')->setAccount($reviewer);
    $this->assertSame(self::TENANT, UnreadablePhones::tenant());
    $this->assertTrue($this->container->get('access_manager')->checkNamedRoute('agency_contact_phone_review.report', [], $reviewer));
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 8, 'roles' => ['authenticated']]));
    $this->assertNull(UnreadablePhones::tenant());

    // Counts only, with derivable phones apart from unreadable ones.
    $row = $requirements();
    $this->assertSame('1 phone number needs review', (string) $row['value']);
    $this->assertSame(RequirementSeverity::Warning, $row['severity']);
    $description = (string) $row['description']['#markup'];
    $this->assertStringContainsString('1 more stored number can be read', $description);
    $this->assertStringContainsString('drush agency:contact-phones:derive', $description);
    $this->assertStringNotContainsString('ask reception', $description);
    $this->assertStringNotContainsString('00000000-0000-4000-8000', $description);

    // An ambiguous installation denies review and says why.
    $this->contact(4, self::OTHER, 'other tenant');
    $this->container->get('current_user')->setAccount($reviewer);
    $this->assertNull(UnreadablePhones::tenant());
    $row = $requirements();
    $this->assertSame('Installation tenant not set', (string) $row['value']);
    $this->assertStringContainsString('/admin/config/system/agency-tenant', (string) $row['description']);
    $this->config('agency.settings')->set('installation_tenant', self::OTHER)->save();
    $this->assertSame(self::OTHER, UnreadablePhones::tenant());
    $this->assertSame('1 phone number needs review', (string) $requirements()['value']);
  }

  /**
   * Cron derives readable numbers in batches and then stays idle.
   */
  public function testCronSweepDerivesReadablePhones(): void {
    $this->contact(1, self::TENANT, 'ask reception');
    $this->contact(2, self::TENANT, '(202) 555-0143');
    $sweep = $this->container->get('agency_commercial_contacts.phone_sweep');
    $this->assertTrue($sweep->schedule());
    $this->assertFalse($sweep->schedule(), 'A queued sweep is not queued twice.');
    $this->runQueue();
    $database = $this->container->get('database');
    $stored = $database->select('agency_commercial_contact', 'c')->fields('c', ['id', 'phone__e164'])->orderBy('id')->execute()->fetchAllKeyed();
    $this->assertSame([1 => NULL, 2 => '+12025550143'], $stored);
    $this->assertSame([2 => '+12025550143'], PhoneDerivation::derived($database, 2));
    $this->assertSame(['unreadable' => 1, 'derivable' => 0], $this->container->get('agency_commercial_contacts.phone_review')->counts(self::TENANT));

    // Only the unreadable phone is left, so the next cron does nothing.
    $this->assertFalse($sweep->schedule());
    $this->contact(3, self::TENANT, '202.555.0100');
    $this->assertTrue($sweep->schedule());
    $this->runQueue();
    $this->assertSame('+12025550100', $database->select('agency_commercial_contact', 'c')->fields('c', ['phone__e164'])->condition('id', 3)->execute()->fetchField());

    // A region change makes more phones readable, so the sweep runs again.
    $this->contact(4, self::TENANT, '020 7946 0958');
    $this->runQueue();
    $this->assertTrue($sweep->schedule());
    $this->runQueue();
    $this->assertFalse($sweep->schedule());
    $this->config('agency_commercial.phone')->set('default_region', 'GB')->save();
    $this->assertSame(['unreadable' => 1, 'derivable' => 1], $this->container->get('agency_commercial_contacts.phone_review')->counts(self::TENANT));
    $this->assertTrue($sweep->schedule());
    $this->runQueue();
    $this->assertSame('+442079460958', $database->select('agency_commercial_contact', 'c')->fields('c', ['phone__e164'])->condition('id', 4)->execute()->fetchField());

    // A batch that fails, here on a contact whose base and revision rows
    // hold different phones, ends the sweep instead of failing every cron.
    $this->contact(5, self::TENANT, '202 555 0177');
    $database->update('agency_commercial_contact_revision')->fields(['phone__value' => '202 555 0178'])->condition('id', 5)->execute();
    $this->assertTrue($sweep->schedule());
    $this->runQueue();
    $this->assertSame(0, $this->container->get('queue')->get(PhoneSweep::QUEUE)->numberOfItems());
    $this->assertFalse($sweep->schedule());
  }

  /**
   * Contacts are indexed by tenant and phone, on install and on update.
   */
  public function testTenantPhoneIndex(): void {
    $schema = $this->container->get('database')->schema();
    $this->assertTrue($schema->indexExists('agency_commercial_contact', ContactStorageSchema::PHONE_INDEX));

    // A site installed before the index: drop it and the stored schema data.
    $schema->dropIndex('agency_commercial_contact', ContactStorageSchema::PHONE_INDEX);
    $store = $this->container->get('keyvalue')->get('entity.storage_schema.sql');
    $data = $store->get('agency_commercial_contact.entity_schema_data');
    unset($data['agency_commercial_contact']['indexes'][ContactStorageSchema::PHONE_INDEX]);
    $store->set('agency_commercial_contact.entity_schema_data', $data);
    $repository = $this->container->get('entity.last_installed_schema.repository');
    $installed = $repository->getLastInstalledDefinition('agency_commercial_contact');
    $handlers = $installed->getHandlerClasses();
    unset($handlers['storage_schema']);
    $installed->set('handlers', $handlers);
    $repository->setLastInstalledDefinition($installed);
    $this->container->get('entity_type.manager')->clearCachedDefinitions();

    $this->container->get('module_handler')->loadInclude('agency_commercial_contacts', 'install');
    $this->assertSame('Contacts are indexed by tenant and normalized phone.', agency_commercial_contacts_update_11001());
    $this->assertTrue($schema->indexExists('agency_commercial_contact', ContactStorageSchema::PHONE_INDEX));
    $this->assertArrayNotHasKey('agency_commercial_contact', $this->container->get('entity.definition_update_manager')->getChangeList());
    $this->assertSame('Contacts are indexed by tenant and normalized phone.', agency_commercial_contacts_update_11001());
  }

  /**
   * Processes the derivation queue until it is empty.
   */
  private function runQueue(): void {
    $queue = $this->container->get('queue')->get(PhoneSweep::QUEUE);
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(PhoneSweep::QUEUE);
    $passes = 0;
    while (is_object($item = $queue->claimItem())) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
      $this->assertLessThan(20, ++$passes);
    }
  }

  /**
   * Streams one export and returns its body.
   */
  private function download(string $format): string {
    $response = PhoneExportController::create($this->container)->export($format);
    $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    $this->assertStringStartsWith('attachment; filename="agency-contact-phones-', (string) $response->headers->get('Content-Disposition'));
    ob_start();
    $response->sendContent();
    return (string) ob_get_clean();
  }

  /**
   * Writes one current contact row as a transfer would.
   */
  private function contact(int $id, string $tenant, string $phone, ?string $e164 = NULL): void {
    $database = $this->container->get('database');
    $database->insert('agency_commercial_contact')->fields([
      'id' => $id,
      'revision_id' => $id,
      'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
      'label' => 'Contact ' . $id,
      'tenant_uuid' => $tenant,
      'phone__value' => $phone,
      'phone__e164' => $e164,
    ])->execute();
    $database->insert('agency_commercial_contact_revision')->fields([
      'id' => $id,
      'revision_id' => $id,
      'phone__value' => $phone,
      'phone__e164' => $e164,
    ])->execute();
  }

}
