<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_engagement\ClientAccess\NotificationJournal;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies notification ordering, authority and atomic evidence on real SQL.
 *
 * Failure cases precede implementation: replay, stale receipts, wrong request,
 * authority drift, failed evidence, caller rollback and stale MySQL snapshots.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientNotificationJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Explicit installed fixture mappings.
   */
  private array $tables = [];

  /**
   * Original worker context captured before any external effect.
   */
  private array $attempt = [];
  /**
   * Controllable current wall clock.
   */
  private int $clock = 1000;
  /**
   * Current authorized actor.
   */
  private int $actor = 7;
  /**
   * Authorization checks performed.
   */
  private int $calls = 0;
  /**
   * Replace authority after the first check.
   */
  private bool $changeActor = FALSE;
  /**
   * Fail after partially persisting required evidence.
   */
  private bool $failEvidence = FALSE;
  /**
   * Advance the clock during current authorization.
   */
  private bool $expireDuringAuthorization = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 64, 'not null' => TRUE];
    $state = ['type' => 'varchar', 'length' => 32, 'not null' => TRUE];
    $integer = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $definitions = [
      'request' => ['id' => $id, 'state' => $state, 'revision' => $integer],
      'grant' => ['id' => $id, 'state' => $state, 'simulation' => $integer],
      'generation' => ['id' => $id, 'request_id' => $id, 'state' => $state],
      'notification' => [
        'id' => $id,
        'generation_id' => $id,
        'state' => $state,
        'provider_ref' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
      ],
      'operation' => ['id' => $id, 'state' => $state, 'fence' => $integer],
      'outbox' => [
        'id' => $id,
        'request_id' => $id,
        'kind' => $state,
        'state' => $state,
        'payload' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
      ],
      'audit' => ['id' => $id, 'operation' => $state, 'request_id' => $id],
    ];
    foreach ($definitions as $name => $fields) {
      $this->tables[$name] = 'notify_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], [
        'fields' => $fields,
        'primary key' => ['id'],
      ]);
    }
    $this->insert('request', ['id' => 'request', 'state' => 'approved', 'revision' => 3]);
    $this->insert('grant', ['id' => 'request', 'state' => 'pending', 'simulation' => 0]);
    $this->insert('generation', ['id' => str_repeat('a', 32), 'request_id' => 'request', 'state' => 'active']);
    $this->insert('notification', [
      'id' => str_repeat('a',
      32),
      'generation_id' => str_repeat('a',
      32),
      'state' => 'unknown',
      'provider_ref' => 'fixture-reference',
    ]);
    $this->insert('operation', ['id' => 'request', 'state' => 'notifying', 'fence' => 1]);
    $this->insert('outbox', [
      'id' => 'prepare',
      'request_id' => 'request',
      'kind' => 'prepare',
      'state' => 'queued',
      'payload' => '{}',
    ]);
    $this->attempt = $this->journal()->preparationAttempt('request', str_repeat('a', 32), 1);
    $this->calls = 0;
  }

  /**
   * Replay and stale events cannot erase terminal delivery observations.
   */
  public function testCaptureOrderingAndReplay(): void {
    $journal = $this->journal();
    $journal->capture($this->event(), 'fixture-reference');
    self::assertSame('accepted', $this->state('notification'));
    $this->refuses(fn() => $journal->capture($this->event(), 'fixture-reference'));
    self::assertSame(1, $this->rowCount('audit'));
    $this->refuses(fn() => $journal->capture($this->event('unknown', 'b'), 'fixture-reference'));
    $journal->capture($this->event('bounced', 'c'), 'fixture-reference');
    $this->refuses(fn() => $journal->capture($this->event('accepted', 'd'), 'fixture-reference'));
    self::assertSame('bounced', $this->state('notification'));
    self::assertSame('pending', $this->state('grant'));
    self::assertSame('active', $this->state('generation'));
    self::assertSame(2, $this->rowCount('audit'));
    self::assertSame(3, $this->rowCount('outbox'));
  }

  /**
   * Malformed, forged and simulated receipts fail without mutations.
   */
  public function testCaptureValidationAndCurrentAuthorization(): void {
    $journal = $this->journal();
    foreach ([
      ['time' => 699],
      ['time' => '1000'],
      ['generation' => 'bad'],
      ['event' => 'bad'],
      ['state' => 'delivered'],
      ['extra' => 1],
    ] as $changes) {
      $this->refuses(fn() => $journal->capture(array_replace($this->event(), $changes), 'fixture-reference'));
    }
    $this->refuses(fn() => $journal->capture($this->event(), 'wrong-reference'));
    $this->set('grant', ['simulation' => 1]);
    $this->refuses(fn() => $journal->capture($this->event(), 'fixture-reference'));
    $this->set('grant', ['simulation' => 0]);
    $this->calls = 0;
    $this->changeActor = TRUE;
    $this->refuses(fn() => $journal->capture($this->event(), 'fixture-reference'));
    self::assertSame(0, $this->rowCount('audit'));
    self::assertSame('unknown', $this->state('notification'));
  }

  /**
   * A fresh event may expire while acquiring current authority.
   */
  public function testCaptureExpiresWhileAuthorizing(): void {
    $event = $this->event();
    $this->expireDuringAuthorization = TRUE;
    $this->refuses(fn() => $this->journal()->capture($event, 'fixture-reference'));
    self::assertSame('unknown', $this->state('notification'));
    self::assertSame(0, $this->rowCount('audit'));
  }

  /**
   * Operator observations pin revision, generation and immutable receipts.
   */
  public function testOperatorReceiptBindingAndMonotonicity(): void {
    $journal = $this->journal();
    $generation = str_repeat('a', 32);
    $this->refuses(fn() => $journal->transport('request', 2, $generation, 'accepted', 'receipt-0001', 'fixture-reference'));
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'short', 'fixture-reference'));
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'wrong'));
    $this->set('generation', ['request_id' => 'other']);
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'fixture-reference'));
    $this->set('generation', ['request_id' => 'request']);
    $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'fixture-reference');
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'not_sent', 'receipt-0002', 'fixture-reference'));
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'fixture-reference'));
    $this->set('request', ['state' => 'cancelled']);
    $journal->transport('request', 3, $generation, 'bounced', 'receipt-0003', 'fixture-reference');
    self::assertSame('bounced', $this->state('notification'));
    self::assertSame('pending', $this->state('grant'));
    self::assertSame(2, $this->rowCount('audit'));
  }

  /**
   * Late synchronous receipts retain stronger observations and denial state.
   */
  public function testSynchronousReceiptPreservesObservation(): void {
    $journal = $this->journal();
    $journal->capture($this->event('bounced'), 'fixture-reference');
    $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    self::assertSame('bounced', $this->state('notification'));
    self::assertSame('unknown', $this->state('operation'));
    self::assertSame('observed', $this->state('outbox', 'prepare'));
    $this->set('notification', ['state' => 'unknown']);
    $this->set('operation', ['state' => 'notifying']);
    $journal->receipt('request', str_repeat('a', 32), 'accepted');
    self::assertSame('notifying', $this->state('operation'));
    $this->set('generation', ['request_id' => 'other']);
    $this->refuses(fn() => $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt));
    self::assertSame('pending', $this->state('grant'));
  }

  /**
   * Required evidence and enclosing transactions keep mutations atomic.
   */
  public function testEvidenceFailureAndCallerRollback(): void {
    $journal = $this->journal();
    $this->failEvidence = TRUE;
    $this->refuses(fn() => $journal->capture($this->event(), 'fixture-reference'));
    self::assertSame('unknown', $this->state('notification'));
    self::assertSame(0, $this->rowCount('audit'));
    self::assertSame(1, $this->rowCount('outbox'));
    $this->failEvidence = FALSE;
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    $journal->capture($this->event(), 'fixture-reference');
    self::assertSame('accepted', $this->state('notification'));
    TransactionScope::rollBack($database, $outer);
    self::assertSame('unknown', $this->state('notification'));
    self::assertSame(0, $this->rowCount('audit'));
  }

  /**
   * A late old receipt cannot complete a newly reapproved preparation.
   */
  public function testOldReceiptCannotCompleteReapproval(): void {
    $journal = $this->journal();
    // The first send is still awaiting its synchronous result. Its transport
    // observation allows cancellation and then a separate approval attempt.
    $this->set('notification', ['state' => 'accepted']);
    $this->set('request', ['state' => 'cancelled', 'revision' => 4]);
    $this->set('generation', ['state' => 'revoked']);
    $this->set('outbox', ['state' => 'cancelled']);
    $this->set('request', ['state' => 'approved', 'revision' => 5]);
    $this->insert('outbox', [
      'id' => 'new-prepare',
      'request_id' => 'request',
      'kind' => 'prepare',
      'state' => 'queued',
      'payload' => '{}',
    ]);
    $this->set('operation', ['state' => 'notifying', 'fence' => 2]);
    $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    self::assertSame('notifying', $this->state('operation'));
    self::assertSame('queued', $this->state('outbox', 'new-prepare'));
    self::assertSame('cancelled', $this->state('outbox', 'prepare'));
    self::assertSame('pending', $this->state('grant'));
    // Either a different approval revision or a different worker fence alone
    // must protect replacement work.
    $this->set('operation', ['state' => 'notifying', 'fence' => 1]);
    $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    self::assertSame('notifying', $this->state('operation'));
    $this->set('request', ['revision' => 3]);
    $this->set('operation', ['state' => 'notifying', 'fence' => 2]);
    $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    self::assertSame('notifying', $this->state('operation'));
    self::assertSame('queued', $this->state('outbox', 'new-prepare'));
  }

  /**
   * Completion touches only originally captured work that is still queued.
   */
  public function testReceiptCompletesOnlyCapturedQueuedWork(): void {
    $journal = $this->journal();
    $this->insert('outbox', [
      'id' => 'unrelated',
      'request_id' => 'request',
      'kind' => 'prepare',
      'state' => 'queued',
      'payload' => '{}',
    ]);
    $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    self::assertSame('observed', $this->state('outbox', 'prepare'));
    self::assertSame('queued', $this->state('outbox', 'unrelated'));
    self::assertSame('succeeded', $this->state('operation'));
    $this->container->get('database')->update($this->tables['outbox'])
      ->fields(['state' => 'cancelled'])->condition('id', 'prepare')->execute();
    $journal->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    self::assertSame('cancelled', $this->state('outbox', 'prepare'));
    self::assertSame('queued', $this->state('outbox', 'unrelated'));
  }

  /**
   * Authority refusal and evidence failure cannot leave partial receipts.
   */
  public function testAuthorityAndAtomicTransportReceipt(): void {
    $journal = $this->journal();
    $generation = str_repeat('a', 32);
    $this->actor = 0;
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'fixture-reference'));
    $this->actor = -1;
    $this->refuses(fn() => $journal->capture($this->event(), 'fixture-reference'));
    $this->refuses(fn() => $journal->receipt('request', $generation, 'accepted', $this->attempt));
    $this->actor = 7;
    $this->calls = 0;
    $this->changeActor = TRUE;
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'fixture-reference'));
    $this->changeActor = FALSE;
    $this->failEvidence = TRUE;
    $this->refuses(fn() => $journal->transport('request', 3, $generation, 'accepted', 'receipt-0001', 'fixture-reference'));
    $this->refuses(fn() => $journal->receipt('request', $generation, 'accepted', $this->attempt));
    self::assertSame('unknown', $this->state('notification'));
    self::assertSame('notifying', $this->state('operation'));
    self::assertSame('queued', $this->state('outbox', 'prepare'));
    self::assertSame(0, $this->rowCount('audit'));
    self::assertSame(1, $this->rowCount('outbox'));
    $this->failEvidence = FALSE;
    $journal->transport('request', 3, $generation, 'not_sent', 'receipt-0002', 'fixture-reference');
    self::assertSame('failed', $this->state('notification'));
    self::assertSame('pending', $this->state('grant'));
  }

  /**
   * A locking decision sees an independent commit beyond a caller snapshot.
   */
  public function testCurrentReceiptAfterIndependentCommit(): void {
    $database = $this->container->get('database');
    $options = $database->getConnectionOptions();
    Database::addConnectionInfo('notify_other', 'default', $options);
    $other = Database::getConnection('default', 'notify_other');
    $outer = $database->startTransaction();
    self::assertSame('unknown', $this->state('notification'));
    $other->update($this->tables['notification'])->fields(['state' => 'bounced'])->condition('id', str_repeat('a', 32))->execute();
    $this->journal()->receipt('request', str_repeat('a', 32), 'accepted', $this->attempt);
    TransactionScope::commit($outer);
    self::assertSame('bounced', $this->state('notification'));
    self::assertSame('unknown', $this->state('operation'));
    Database::closeConnection('default', 'notify_other');
    Database::removeConnection('notify_other');
  }

  /**
   * Builds explicit current authority and same-connection evidence adapters.
   */
  private function journal(): NotificationJournal {
    return new NotificationJournal($this->container->get('database'), array_diff_key($this->tables, ['audit' => TRUE]), function (string $command): int {
      $this->calls++;
      if ($this->expireDuringAuthorization) {
        $this->clock = 1400;
      }
      return $this->changeActor && $this->calls > 1 ? $this->actor + 1 : $this->actor;
    }, function (string $operation, string $id, array $metadata): void {
      $this->insert('audit', ['id' => bin2hex(random_bytes(16)), 'operation' => $operation, 'request_id' => $id]);
      if ($this->failEvidence) {
        throw new \RuntimeException('Required evidence unavailable.');
      }
    }, fn(): int => $this->clock);
  }

  /**
   * Creates a synthetic authenticated capture payload.
   */
  private function event(string $state = 'accepted', string $id = 'e'): array {
    return ['generation' => str_repeat('a', 32), 'event' => str_repeat($id, 32), 'state' => $state, 'time' => 1000];
  }

  /**
   * Requires a command refusal instead of swallowing assertion failures.
   */
  private function refuses(\Closure $call): void {
    try {
      $call();
    }
    catch (\Exception $error) {
      self::assertNotSame('', $error->getMessage());
      return;
    }
    self::fail('Invalid notification command succeeded.');
  }

  /**
   * Seeds an explicitly mapped fixture row.
   */
  private function insert(string $table, array $fields): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Changes fixture state before the command under test.
   */
  private function set(string $table, array $fields): void {
    $this->container->get('database')->update($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Reads persisted state after the owned command or rollback.
   */
  private function state(string $table, ?string $id = NULL): string {
    $query = $this->container->get('database')->select($this->tables[$table], 'r')->fields('r', ['state']);
    if ($id !== NULL) {
      $query->condition('id', $id);
    }
    return (string) $query->execute()->fetchField();
  }

  /**
   * Counts persisted fixture rows after commit or rollback.
   */
  private function rowCount(string $table): int {
    return (int) $this->container->get('database')->select($this->tables[$table], 'r')->countQuery()->execute()->fetchField();
  }

}
