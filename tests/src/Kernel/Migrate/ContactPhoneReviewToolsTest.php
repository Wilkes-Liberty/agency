<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Form\InstallationTenantForm;
use Drupal\agency\Tenant\TenantContextInterface;
use Drupal\agency_commercial_contacts\ContactEditLinkResolverInterface;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\PhoneReviewGrantInterface;
use Drupal\agency_contact_phone_review\Controller\PhoneExportController;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\UserSession;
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

    // Permission alone is not enough: the tenant grant is required.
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
