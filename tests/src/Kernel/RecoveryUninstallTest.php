<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_staff\Storage\DomainStore;
use Drupal\Core\Extension\ModuleUninstallValidatorException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Routine uninstall must preserve SQL recovery data before dropping schemas.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class RecoveryUninstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'key', 'encrypt', 'audit_chain',
    'agency', 'agency_migrate', 'agency_workforce', 'agency_commercial',
    'field', 'text', 'options', 'datetime', 'taxonomy', 'field_guard',
    'agency_staff', 'agency_agreement', 'agency_roster', 'agency_availability',
    'agency_credential', 'agency_expense', 'agency_personnel', 'agency_proposal',
  ];

  /**
   * Slice 5 entity types whose rows are append-only history.
   */
  private const HISTORY_TYPES = [
    'agency_roster' => ['agency_roster_participation'],
    'agency_availability' => ['agency_availability', 'agency_availability_hold'],
    'agency_credential' => ['agency_credential', 'agency_credential_verification'],
    'agency_expense' => ['agency_expense'],
    'agency_personnel' => ['agency_arrangement'],
    'agency_proposal' => [
      'agency_solicitation',
      'agency_compliance_requirement',
      'agency_proposal_response',
      'agency_proposal_submission',
    ],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('agency_opportunity');
    $this->installEntitySchema('agency_activity');
    $this->installEntitySchema('agency_correction_request');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('agency_agreement');
    foreach (DomainStore::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    foreach (self::HISTORY_TYPES as $types) {
      foreach ($types as $type) {
        $this->installEntitySchema($type);
      }
    }
    $handler = $this->container->get('module_handler');
    $modules = [
      'agency', 'agency_migrate', 'agency_workforce', 'agency_commercial',
      ...array_keys(self::HISTORY_TYPES),
    ];
    foreach ($modules as $module) {
      $handler->loadInclude($module, 'install');
      $schema = ($module . '_schema')();
      $this->installSchema($module, array_keys($schema));
    }
  }

  /**
   * Actual removal refuses even a single retained or undelivered record.
   *
   * @dataProvider protectedTables
   */
  #[DataProvider('protectedTables')]
  public function testPopulatedRecoveryTablesBlockUninstall(string $module, string $table): void {
    $database = $this->container->get('database');
    $schema = ($module . '_schema')();
    $row = [];
    foreach ($schema[$table]['fields'] as $name => $field) {
      if ($field['type'] === 'serial' || empty($field['not null'])) {
        continue;
      }
      $row[$name] = $field['default'] ?? (in_array($field['type'], ['int', 'float', 'numeric'], TRUE) ? 1 : 'synthetic');
    }
    if ($table === 'agency_migrate_identity_reservation') {
      $row['kind'] = 'id';
    }
    if ($table === 'agency_migrate_rollback_record') {
      $row['origin'] = 'create';
    }
    if ($table === 'agency_billing_review') {
      $row['decision'] = 'deny';
    }
    if ($table === 'agency_personnel_grant') {
      // Origin stores baseline, legacy, or agency. The placeholder is longer.
      $row['origin'] = 'agency';
    }
    $database->insert($table)->fields($row)->execute();
    $before = $database->select($table, 'r')->fields('r')->execute()->fetchAll();
    try {
      $this->container->get('module_installer')->uninstall([$module]);
      $this->fail('Uninstall must refuse while recovery records remain.');
    }
    catch (ModuleUninstallValidatorException $exception) {
      $this->assertStringContainsString('recovery', $exception->getMessage());
    }
    $this->assertTrue($this->container->get('module_handler')->moduleExists($module));
    $this->assertTrue($database->schema()->tableExists($table));
    $this->assertEquals($before, $database->select($table, 'r')->fields('r')->execute()->fetchAll());
  }

  /**
   * Lists each independent SQL recovery store subject to module removal.
   */
  public static function protectedTables(): array {
    return [
      'account request' => ['agency_commercial', 'agency_account_number_request'],
      'account reservation' => ['agency_commercial', 'agency_account_number_registry'],
      'operating cursor' => ['agency_commercial', 'agency_operating_clock'],
      'operating work' => ['agency_commercial', 'agency_operating_run'],
      'billing instruction' => ['agency_commercial', 'agency_billing_instruction'],
      'billing delivery intent' => ['agency_commercial', 'agency_billing_instruction_dispatch'],
      'billing review' => ['agency_commercial', 'agency_billing_review'],
      'intake receipt' => ['agency_commercial', 'agency_intake_request'],
      'activity input receipt' => ['agency_commercial', 'agency_activity_request'],
      'invitation receipt' => ['agency_workforce', 'agency_workforce_receipt'],
      'invitation evidence' => ['agency_workforce', 'agency_workforce_outbox'],
      'invitation digest custody' => ['agency_workforce', 'agency_workforce_invitation'],
      'signed document mapping custody' => ['agency_workforce', 'agency_signed_document_mapping'],
      'personnel grant enrollment' => ['agency_workforce', 'agency_personnel_grant_enrollment'],
      'personnel grant row' => ['agency_workforce', 'agency_personnel_grant'],
      'personnel grant terminal' => ['agency_workforce', 'agency_personnel_grant_terminal'],
      'personnel grant disposition' => ['agency_workforce', 'agency_personnel_grant_disposition'],
      'shared identity reservations' => ['agency_migrate', 'agency_migrate_identity_reservation'],
      'migration lineage' => ['agency_migrate', 'agency_migrate_lineage'],
      'migration run' => ['agency_migrate', 'agency_migrate_run'],
      'migration evidence' => ['agency_migrate', 'agency_migrate_outbox'],
      'migration journal' => ['agency_migrate', 'agency_migrate_write_log'],
      'rollback receipt' => ['agency_migrate', 'agency_migrate_rollback_receipt'],
      'orphan disposition binding' => ['agency_migrate', 'agency_migrate_disposition_binding'],
      'rollback provenance' => ['agency_migrate', 'agency_migrate_rollback_record'],
      'authority event' => ['agency_migrate', 'agency_migrate_authority_event'],
      'authority state' => ['agency_migrate', 'agency_migrate_authority_state'],
      'roster evidence' => ['agency_roster', 'agency_roster_outbox'],
      'roster receipt' => ['agency_roster', 'agency_roster_intent'],
      'roster fence' => ['agency_roster', 'agency_roster_open'],
      'availability evidence' => ['agency_availability', 'agency_availability_outbox'],
      'availability receipt' => ['agency_availability', 'agency_availability_intent'],
      'credential evidence' => ['agency_credential', 'agency_credential_outbox'],
      'credential receipt' => ['agency_credential', 'agency_credential_intent'],
      'credential head' => ['agency_credential', 'agency_credential_head'],
      'expense evidence' => ['agency_expense', 'agency_expense_outbox'],
      'expense receipt' => ['agency_expense', 'agency_expense_intent'],
      'reimbursement obligation' => ['agency_expense', 'agency_expense_obligation'],
      'arrangement evidence' => ['agency_personnel', 'agency_arrangement_outbox'],
      'arrangement receipt' => ['agency_personnel', 'agency_arrangement_intent'],
      'proposal evidence' => ['agency_proposal', 'agency_proposal_outbox'],
      'proposal receipt' => ['agency_proposal', 'agency_proposal_intent'],
      'proposal coverage' => ['agency_proposal', 'agency_proposal_coverage'],
    ];
  }

  /**
   * A Slice 5 module refuses uninstall while it holds any history record.
   *
   * Failure mode: uninstall drops append-only history, such as a roster
   * transition or a credential decision, along with the module's tables.
   *
   * @dataProvider historyTypes
   */
  #[DataProvider('historyTypes')]
  public function testRecordedHistoryBlocksUninstall(string $module, string $type): void {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $storage->create([])->save();
    $reasons = $this->container->get('module_installer')->validateUninstall([$module]);
    $this->assertArrayHasKey($module, $reasons);
    $this->assertStringContainsString('recovery', implode(' ', array_map('strval', $reasons[$module])));
    try {
      $this->container->get('module_installer')->uninstall([$module]);
      $this->fail('Uninstall must refuse while history records remain.');
    }
    catch (ModuleUninstallValidatorException $exception) {
      $this->assertStringContainsString('recovery', $exception->getMessage());
    }
    $this->assertTrue($this->container->get('module_handler')->moduleExists($module));
    $this->assertSame(1, (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * Lists each Slice 5 history entity type and its owning module.
   */
  public static function historyTypes(): array {
    $cases = [];
    foreach (self::HISTORY_TYPES as $module => $types) {
      foreach ($types as $type) {
        $cases[$type] = [$module, $type];
      }
    }
    return $cases;
  }

  /**
   * Parent removal previews and execution both protect populated dependencies.
   *
   * @dataProvider populatedChildren
   */
  #[DataProvider('populatedChildren')]
  public function testParentRemovalProtectsChildRecords(string $module, string $table, array $row): void {
    $database = $this->container->get('database');
    $database->insert($table)->fields($row)->execute();
    $before = $database->select($table, 'r')->fields('r')->execute()->fetchAll();
    $reasons = $this->container->get('module_installer')->validateUninstall(['agency']);
    $this->assertArrayHasKey('agency', $reasons);
    $this->assertNotEmpty($reasons['agency']);
    try {
      $this->container->get('module_installer')->uninstall(['agency']);
      $this->fail('Parent uninstall must preserve dependent recovery records.');
    }
    catch (ModuleUninstallValidatorException $exception) {
      $this->assertStringContainsString('recovery', $exception->getMessage());
    }
    $this->assertTrue($this->container->get('module_handler')->moduleExists('agency'));
    $this->assertTrue($this->container->get('module_handler')->moduleExists($module));
    $this->assertEquals($before, $database->select($table, 'r')->fields('r')->execute()->fetchAll());
  }

  /**
   * Supplies retained records in each protected child module.
   */
  public static function populatedChildren(): array {
    return [
      'migration' => [
        'agency_migrate', 'agency_migrate_authority_state',
        [
          'domain' => 'synthetic',
          'state' => 'legacy',
          'version' => 1,
          'changed' => 1,
          'actor_hash' => 'synthetic',
          'reason' => 'synthetic',
        ],
      ],
      'invitations' => [
        'agency_workforce', 'agency_workforce_outbox',
        ['id' => 'synthetic', 'operation' => 'accepted', 'metadata' => '{}', 'recorded' => 1],
      ],
      'corrections' => [
        'agency', 'agency_correction_intent',
        ['id' => 'synthetic', 'payload_hash' => 'synthetic', 'receipt' => '{}'],
      ],
    ];
  }

  /**
   * Incomplete storage cannot establish that retained records are absent.
   */
  public function testUnreadableRecoveryStorageRefuses(): void {
    $this->container->get('database')->schema()->dropTable('agency_workforce_receipt');
    $reasons = $this->container->get('module_installer')->validateUninstall(['agency_workforce']);
    $this->assertArrayHasKey('agency_workforce', $reasons);
    $this->assertNotEmpty($reasons['agency_workforce']);
  }

  /**
   * Empty installations retain Drupal's ordinary removal behavior.
   *
   * @dataProvider emptyModules
   */
  #[DataProvider('emptyModules')]
  public function testEmptyModuleCanBeUninstalled(string $module): void {
    $database = $this->container->get('database');
    $tables = array_keys(($module . '_schema')());
    $this->assertSame([], $this->container->get('module_installer')->validateUninstall([$module]));
    $this->assertTrue($this->container->get('module_installer')->uninstall([$module]));
    $this->assertFalse($this->container->get('module_handler')->moduleExists($module));
    foreach ($tables as $table) {
      $this->assertFalse($database->schema()->tableExists($table));
    }
  }

  /**
   * Lists modules that remain removable before they contain recovery data.
   */
  public static function emptyModules(): array {
    return [
      'invitations' => ['agency_workforce'],
      'migration' => ['agency_migrate'],
      'commercial' => ['agency_commercial'],
      'roster' => ['agency_roster'],
      'availability' => ['agency_availability'],
      'credential' => ['agency_credential'],
      'expense' => ['agency_expense'],
      'personnel' => ['agency_personnel'],
      'proposal' => ['agency_proposal'],
    ];
  }

}
