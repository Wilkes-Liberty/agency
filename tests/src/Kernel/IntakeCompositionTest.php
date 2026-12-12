<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\Exception\IntakeRefusal;
use Drupal\agency_intake\IntakeComposition;
use Drupal\agency_intake\IntakePrincipal;
use Drupal\agency_intake\MappedIntakeOutbox;
use Drupal\agency_intake\MappedIntakeTools;
use Drupal\agency_intake\OutboxActions;
use Drupal\agency_intake\OutboxReceipts;
use Drupal\agency_intake\RequestDelivery;
use Drupal\agency_intake\UnavailableIntakeOutbox;
use Drupal\agency_intake\UnavailableIntakeTools;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\PhpSerialize;
use Drupal\Core\KeyValueStore\KeyValueDatabaseFactory;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * Unavailable defaults stay closed; qualified host mappings wire writers.
 *
 * Failure modes: missing table, incomplete columns, bad lock prefix, missing
 * tenant, foreign/missing receipts and tools that never dump vendor keys.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeCompositionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Controllable clock for outbox leases.
   */
  private int $now = 1000;

  /**
   * Default container hatches remain refusing until a host replaces them.
   */
  public function testDefaultsStayUnavailable(): void {
    $this->assertInstanceOf(
      UnavailableIntakeOutbox::class,
      $this->container->get('agency_intake.outbox'),
    );
    $this->assertInstanceOf(
      UnavailableIntakeTools::class,
      $this->container->get('agency_intake.tools'),
    );
    $principal = new IntakePrincipal('tenant-a');
    try {
      $this->container->get('agency_intake.outbox')->enqueue($principal, '1');
      $this->fail('Default outbox must refuse.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
    }
    try {
      $this->container->get('agency_intake.tools')->status($principal, '1');
      $this->fail('Default tools must refuse.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
    }
  }

  /**
   * Incomplete outbox mappings refuse before any writer is constructed.
   */
  public function testUnqualifiedOutboxMappingIsRefused(): void {
    $database = $this->container->get('database');
    try {
      IntakeComposition::assertOutboxTable($database, 'MissingTable');
      $this->fail('Invalid table names must be unqualified.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('intake_outbox_unqualified', $exception->getMessage());
    }
    try {
      IntakeComposition::assertOutboxTable($database, 'intake_outbox');
      $this->fail('Missing tables must be unqualified.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('intake_outbox_unqualified', $exception->getMessage());
    }
    $this->installOutboxTable(FALSE);
    try {
      IntakeComposition::assertOutboxTable($database, 'intake_outbox');
      $this->fail('Incomplete columns must be unqualified.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('intake_outbox_unqualified', $exception->getMessage());
    }
    try {
      IntakeComposition::assertLockPrefix('');
      $this->fail('Empty lock prefixes must be unqualified.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('intake_lock_unqualified', $exception->getMessage());
    }
  }

  /**
   * Qualified mappings construct writers that enqueue and deliver once.
   */
  public function testQualifiedOutboxWiringProcessesWithoutDuplicates(): void {
    $this->installOutboxTable();
    $database = $this->container->get('database');
    $time = $this->clock();
    $lock = $this->container->get('lock');
    $receipts = IntakeComposition::outboxReceipts($database, $time, 'intake_outbox');
    $actions = IntakeComposition::outboxActions($database, $receipts, $lock, $time, 'synthetic.outbox:');
    $this->assertInstanceOf(OutboxReceipts::class, $receipts);
    $this->assertInstanceOf(OutboxActions::class, $actions);

    $effects = 0;
    $outbox = new MappedIntakeOutbox(
      $receipts,
      $actions,
      static function (IntakePrincipal $principal, string $id): ?array {
        if ($principal->tenantId !== 'tenant-a' || $id !== '4') {
          return NULL;
        }
        return [
          'actions' => ['audit'],
          'fields' => [
            'submission_uuid' => 'receipt-a',
            'submission_id' => 4,
            'request_type_id' => 'request-a',
            'actor_uid' => 7,
            'effective_uid' => 8,
          ],
        ];
      },
      static fn (): array => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        return ['state' => 'succeeded', 'result' => 'audit-1'];
      },
    );

    $owner = new IntakePrincipal('tenant-a');
    $this->assertSame(['outcome' => 'queued', 'id' => '4'], $outbox->enqueue($owner, '4'));
    $this->assertSame(['outcome' => 'queued', 'id' => '4'], $outbox->enqueue($owner, '4'));
    $this->assertSame('queued', $receipts->load('receipt-a', 'audit')->state);
    $this->assertSame(['outcome' => 'processed', 'id' => '4'], $outbox->process($owner, '4', 'audit'));
    $this->assertSame(['outcome' => 'processed', 'id' => '4'], $outbox->process($owner, '4', 'audit'));
    $this->assertSame(1, $effects);
    $this->assertSame('succeeded', $receipts->load('receipt-a', 'audit')->state);

    try {
      $outbox->enqueue(new IntakePrincipal('tenant-b'), '4');
      $this->fail('Foreign tenant must share not_found.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
    }
    try {
      $outbox->enqueue($owner, 'missing');
      $this->fail('Missing receipts must share not_found.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
    }
  }

  /**
   * Qualified tools confirm occupancy without dumping vendor identifiers.
   */
  public function testQualifiedToolsOmitVendorPayload(): void {
    $store = (new KeyValueDatabaseFactory(new PhpSerialize(), $this->container->get('database')))
      ->get('synthetic_delivery');
    $tools = IntakeComposition::tools($store);
    $this->assertInstanceOf(MappedIntakeTools::class, $tools);
    $delivery = IntakeComposition::requestDelivery(
      $store,
      $this->container->get('lock'),
      new NullLogger(),
      'synthetic_delivery:',
    );
    $this->assertInstanceOf(RequestDelivery::class, $delivery);

    $owner = new IntakePrincipal('tenant-a');
    try {
      $tools->status($owner, '9');
      $this->fail('Absent markers must be not_found.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
    }

    $store->set('9', RequestDelivery::PENDING_MARKER);
    $store->set('8', 'SUP-88');
    $status = $tools->status($owner, '9');
    $lookup = $tools->lookup($owner, 'SUP-88');
    $pending = $tools->pending($owner);
    foreach ([$status, $lookup, $pending] as $body) {
      $this->assertSame(['outcome' => 'found'], $body);
      $this->assertArrayNotHasKey('external_key', $body);
      $this->assertArrayNotHasKey('submission', $body);
      $this->assertArrayNotHasKey('status', $body);
    }
    try {
      $tools->lookup($owner, 'SUP-missing');
      $this->fail('Unknown external keys must be not_found.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
    }
    try {
      IntakeComposition::tools($store, '');
      $this->fail('Empty pending markers must be unqualified.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('intake_tools_unqualified', $exception->getMessage());
    }
  }

  /**
   * Creates the synthetic outbox table, optionally omitting a required column.
   */
  private function installOutboxTable(bool $complete = TRUE): void {
    $fields = [];
    $lengths = [
      'submission_uuid' => 128,
      'action' => 32,
      'state' => 32,
      'idempotency_key' => 192,
      'request_type_id' => 128,
      'last_error_class' => 255,
      'result_ref' => 255,
    ];
    foreach ($lengths as $name => $length) {
      $fields[$name] = [
        'type' => 'varchar',
        'length' => $length,
        'not null' => TRUE,
        'default' => $name === 'state' ? 'queued' : '',
      ];
    }
    foreach (['submission_id', 'attempt', 'actor_uid', 'effective_uid', 'available'] as $name) {
      $fields[$name] = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    }
    if (!$complete) {
      unset($fields['last_error_class']);
    }
    $this->container->get('database')->schema()->createTable('intake_outbox', [
      'fields' => $fields,
      'primary key' => ['submission_uuid', 'action'],
      'unique keys' => ['idempotency' => ['idempotency_key']],
    ]);
  }

  /**
   * Shared controllable clock.
   */
  private function clock(): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    return $time;
  }

}
