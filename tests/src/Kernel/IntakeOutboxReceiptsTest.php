<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\OutboxReceipts;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Real SQL receipts, transaction visibility and stale-worker exclusion.
 *
 * Failure modes: changed replay, rolled-back intent, premature delivery,
 * competing claims, stale completion and reclaiming terminal work.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeOutboxReceiptsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Controllable lease clock shared by independent connections.
   */
  private int $now = 1000;

  /**
   * Writer over actual SQL receipt storage.
   */
  private OutboxReceipts $receipts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
    $this->container->get('database')->schema()->createTable('intake_outbox', [
      'fields' => $fields,
      'primary key' => ['submission_uuid', 'action'],
      'unique keys' => ['idempotency' => ['idempotency_key']],
    ]);
    $this->receipts = $this->store($this->container->get('database'));
  }

  /**
   * A repeated intent preserves the original identity and queued input.
   */
  public function testOutboxOriginalReceiptSurvivesReplay(): void {
    $this->assertTrue($this->receipts->record($this->intent()));
    $this->assertFalse($this->receipts->record(array_replace($this->intent(), [
      'actor_uid' => 99,
      'submission_id' => 88,
      'request_type_id' => 'changed',
    ])));
    $row = $this->receipts->load('receipt-a', 'crm');
    $this->assertSame(7, (int) $row->actor_uid);
    $this->assertSame(4, (int) $row->submission_id);
    $this->assertSame('request-a', $row->request_type_id);
    $this->assertTrue($this->receipts->record($this->intent('audit')));
    $this->assertCount(2, $this->receipts->due(10));
  }

  /**
   * Rolled-back receipt transactions cannot leave dispatchable work.
   */
  public function testOutboxReceiptRollbackAndPrematureClaim(): void {
    $transaction = $this->container->get('database')->startTransaction();
    $this->receipts->record($this->intent());
    $row = $this->receipts->load('receipt-a', 'crm');
    $this->assertNull($this->receipts->claim($row));
    $transaction->rollBack();
    $this->assertNull($this->receipts->load('receipt-a', 'crm'));
    $this->assertSame([], $this->receipts->due(10));
  }

  /**
   * Two connections cannot claim the same attempt or bypass its lease.
   */
  public function testOutboxIndependentClaimsAndLease(): void {
    $this->receipts->record($this->intent());
    $db = $this->container->get('database');
    $options = $db->getConnectionOptions();
    $class = $db::class;
    $other = $this->store(new $class($class::open($options), $options));
    $snapshot = $other->load('receipt-a', 'crm');
    $claim = $this->receipts->claim($snapshot);
    $this->assertNotNull($claim);
    $this->assertSame(1, (int) $claim->attempt);
    $this->assertNull($other->claim($snapshot));
    $this->assertNull($other->claim($other->load('receipt-a', 'crm')));
    $this->assertSame([], $other->due(10));
    $this->now += 181;
    $this->assertCount(1, $other->due(10));
    $next = $other->claim($other->load('receipt-a', 'crm'));
    $this->assertNotNull($next);
    $this->assertSame(2, (int) $next->attempt);
  }

  /**
   * A late worker cannot overwrite a reclaimed or completed attempt.
   */
  public function testOutboxStaleCompletionCannotOverwriteSuccess(): void {
    $this->receipts->record($this->intent());
    $first = $this->receipts->claim($this->receipts->load('receipt-a', 'crm'));
    $this->now += 181;
    $second = $this->receipts->claim($this->receipts->load('receipt-a', 'crm'));
    $this->assertFalse($this->receipts->finish($first, 'queued', '', 'old_failure'));
    $this->assertTrue($this->receipts->finish($second, 'succeeded', 'record:42'));
    $this->assertFalse($this->receipts->finish($first, 'queued', '', 'old_failure'));
    $row = $this->receipts->load('receipt-a', 'crm');
    $this->assertSame('succeeded', $row->state);
    $this->assertSame('record:42', $row->result_ref);
    $this->assertSame('', $row->last_error_class);
    $this->assertNull($this->receipts->claim($row));
    $this->assertSame([], $this->receipts->due(10));
  }

  /**
   * Queued disposition requires the observed state to remain current.
   */
  public function testOutboxUnclaimedDispositionIsFenced(): void {
    $this->receipts->record($this->intent());
    $snapshot = $this->receipts->load('receipt-a', 'crm');
    $claimed = $this->receipts->claim($snapshot);
    $this->assertFalse($this->receipts->finish($snapshot, 'dead', '', 'policy_denied'));
    $this->assertTrue($this->receipts->finish($claimed, 'pending_reconcile', '', 'uncertain_delivery'));
    $this->now += 1000;
    $this->assertSame([], $this->receipts->due(10));
  }

  /**
   * Failed persistence must throw instead of pretending completion succeeded.
   */
  public function testOutboxPersistenceFailureIsVisible(): void {
    $this->receipts->record($this->intent());
    $row = $this->receipts->claim($this->receipts->load('receipt-a', 'crm'));
    $this->container->get('database')->schema()->dropTable('intake_outbox');
    $this->expectException(DatabaseExceptionWrapper::class);
    $this->receipts->finish($row, 'succeeded');
  }

  /**
   * Constructs an independent connection with the same controllable clock.
   */
  private function store(Connection $database): OutboxReceipts {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn(): int => $this->now);
    return new OutboxReceipts($database, $time, 'intake_outbox');
  }

  /**
   * Returns metadata-only synthetic receipt fields.
   */
  private function intent(string $action = 'crm'): array {
    return [
      'submission_uuid' => 'receipt-a',
      'action' => $action,
      'submission_id' => 4,
      'idempotency_key' => 'receipt-a:' . $action,
      'request_type_id' => 'request-a',
      'actor_uid' => 7,
      'effective_uid' => 8,
    ];
  }

  /**
   * Identity delimiters cannot make different intents share a request key.
   */
  public function testOutboxAmbiguousIdentityIsRejected(): void {
    foreach ([['receipt-a:child', 'crm'], ['receipt-a', 'child:crm']] as [$uuid, $action]) {
      $fields = array_replace($this->intent(), [
        'submission_uuid' => $uuid,
        'action' => $action,
        'idempotency_key' => $uuid . ':' . $action,
      ]);
      try {
        $this->receipts->record($fields);
        $this->fail('Identity components cannot contain the request delimiter.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame([], $this->receipts->due(10));
      }
    }
  }

}
