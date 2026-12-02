<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\OperatingRunScheduler;
use Drupal\agency_commercial\SharedCommercialSequence;
use Drupal\Tests\agency\Traits\CommercialSequenceFixtureTrait;
use Drupal\agency_commercial\OperatingRunQueue;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies durable scheduling through real queue and cursor storage.
 *
 * Failure modes: duplicate polling, phantom history, overwritten live claims,
 * unbounded catchup, invalid schedules, partial queue/cursor writes, enclosing
 * rollback, deferred commit failure and conflicting seat writers.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialOperatingRunSchedulerTest extends KernelTestBase {

  use CommercialSequenceFixtureTrait;

  /**
   * Optional explicit allocation selected only by the integration case.
   */
  private ?SharedCommercialSequence $sequence = NULL;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'agency', 'agency_commercial'];

  /**
   * Synthetic UTC schedule instant.
   */
  private int $now = 1798761600;

  /**
   * Commit-only failure injection.
   */
  private bool $commitFails = FALSE;

  /**
   * Observed lock order for multiple seats.
   */
  private array $locked = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $db = $this->container->get('database');
    $db->schema()->createTable('operating_queue', [
      'description' => 'Durable scheduled reviews; one result per scheduled occurrence.',
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'routine' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'seat' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'scheduled_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'status' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE, 'default' => 'queued'],
        'attempts' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        'available_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'lease_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
        'lease_until' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0],
        'claimant' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        'result_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
        'context_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
        'context_reads' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        'finished_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0],
        'reviewed_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0],
        'draft' => ['type' => 'text', 'size' => 'big'],
        'failure_code' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
        'review_status' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE, 'default' => 'pending'],
        'reviewer' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        'created' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'changed' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
      'unique keys' => ['occurrence' => ['routine', 'scheduled_at']],
      'indexes' => [
        'claim' => ['seat', 'status', 'available_at'],
        'expiry' => ['status', 'lease_until'],
        'review' => ['review_status', 'status', 'id'],
      ],
    ]);
    $db->schema()->createTable('operating_seats', [
      'fields' => ['seat' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE]],
      'primary key' => ['seat'],
    ]);
    foreach (OperatingRunQueue::SEATS as $seat) {
      $db->insert('operating_seats')->fields(['seat' => $seat])->execute();
    }
    $db->schema()->createTable('operating_clock', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'through' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $db->insert('operating_seats')->fields(['seat' => 'scheduler'])->execute();
  }

  /**
   * Activation creates only current work and repeated polls are exact no-ops.
   */
  public function testOperatingSchedulerFirstPollAndReplay(): void {
    $this->sequence = $this->sharedSequence('operating_queue');
    $scheduler = $this->scheduler();
    $scheduler->tick($this->routines());
    $before = $this->rows();
    $this->assertCount(1, $before);
    $this->assertSame(2001, (int) $before[0]['id']);
    $this->assertSame($this->now, (int) $before[0]['scheduled_at']);
    $this->assertSame($this->now, $this->cursor());
    $scheduler->tick($this->routines());
    $this->assertSame($before, $this->rows());
    $this->now -= 60;
    $scheduler->tick($this->routines());
    $this->assertSame($before, $this->rows());
    $this->assertSame($this->now + 60, $this->cursor());
    $this->assertSame(1, $this->sequenceReservations());
  }

  /**
   * Catchup coalesces unclaimed work while preserving a running lease.
   */
  public function testOperatingSchedulerCatchupPreservesClaims(): void {
    $scheduler = $this->scheduler();
    $scheduler->tick($this->routines());
    $db = $this->container->get('database');
    $db->update('operating_queue')->fields(['status' => 'running', 'lease_hash' => 'synthetic-lease', 'claimant' => 17])->execute();
    $claimed = $this->rows()[0];
    $this->now += 3 * 86400;
    $scheduler->tick($this->routines());
    $rows = $this->rows();
    $this->assertSame($claimed, $rows[0]);
    $this->assertSame(['running', 'skipped', 'skipped', 'queued'], array_column($rows, 'status'));
    $this->assertSame($this->now, $this->cursor());
    $this->now += 30 * 86400;
    $scheduler->tick($this->routines());
    $rows = $this->rows();
    $this->assertCount(1, array_filter($rows, fn(array $r): bool => $r['failure_code'] === 'catchup_window_exceeded'));
    $this->assertCount(1, array_filter($rows, fn(array $r): bool => $r['status'] === 'queued'));
    $this->assertCount(13, $rows);
    $this->assertSame($claimed, $rows[0]);
  }

  /**
   * Invalid schedules and unsupported seats never advance the cursor.
   */
  public function testOperatingSchedulerInvalidConfiguration(): void {
    foreach ([[], ['daily' => ['seat' => 'unknown']], ['daily' => ['seat' => 'steward']]] as $routines) {
      try {
        $this->scheduler()->tick($routines);
        $this->fail('Invalid schedule must be rejected.');
      }
      catch (\LogicException) {
        $this->assertSame([], $this->rows());
        $this->assertFalse($this->cursor());
      }
    }
  }

  /**
   * All seats are locked in stable order and the caller owns its transaction.
   */
  public function testOperatingSchedulerOrderAndEnclosingRollback(): void {
    $routines = $this->routines();
    $routines['another'] = $routines['daily'];
    $routines['another']['seat'] = 'intake';
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    $this->scheduler()->tick($routines);
    $this->assertSame(['scheduler', 'delivery', 'intake', 'renewal', 'steward'], $this->locked);
    $this->assertCount(2, $this->rows());
    IntakeTransaction::rollBack($db, $transaction);
    $this->assertSame([], $this->rows());
    $this->assertFalse($this->cursor());
  }

  /**
   * A later insertion failure rolls back earlier queue rows and the cursor.
   */
  public function testOperatingSchedulerPartialWriteRollback(): void {
    $routines = $this->routines();
    $routines['second'] = $routines['daily'];
    $db = $this->container->get('database');
    $db->insert('operating_queue')->fields([
      'routine' => 'second',
      'seat' => 'steward',
      'scheduled_at' => $this->now,
      'available_at' => $this->now,
      'created' => $this->now,
      'changed' => $this->now,
    ])->execute();
    $before = $this->rows();
    try {
      $this->scheduler()->tick($routines);
      $this->fail('A duplicate occurrence must roll back the entire batch.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertSame($before, $this->rows());
      $this->assertFalse($this->cursor());
    }
  }

  /**
   * Deferred commit failure propagates on both work and early no-work returns.
   */
  public function testOperatingSchedulerCommitFailure(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred foreign keys require PostgreSQL.');
    }
    $db->query('CREATE TABLE {scheduler_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {scheduler_child} (id integer REFERENCES {scheduler_parent} (id) DEFERRABLE INITIALLY DEFERRED)');
    try {
      foreach ([FALSE, TRUE] as $noWork) {
        if ($noWork) {
          $db->insert('operating_clock')->fields(['id' => 1, 'through' => $this->now])->execute();
        }
        $this->commitFails = TRUE;
        try {
          $this->scheduler()->tick($this->routines());
          $this->fail('Commit failure must reach the caller.');
        }
        catch (\Exception $error) {
          $this->assertStringContainsString('scheduler_child', $error->getMessage());
        }
        $this->assertSame([], $this->rows());
        $this->assertSame($noWork ? $this->now : FALSE, $this->cursor());
        $this->assertFalse($db->inTransaction());
      }
      $this->commitFails = FALSE;
      $this->now += 86400;
      $this->scheduler()->tick($this->routines());
      $this->assertCount(1, $this->rows());
    }
    finally {
      $db->schema()->dropTable('scheduler_child');
      $db->schema()->dropTable('scheduler_parent');
    }
  }

  /**
   * Claim workers and scheduling cannot change the same seat concurrently.
   */
  public function testOperatingSchedulerIndependentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Independent writer timeout requires PostgreSQL.');
    }
    Database::addConnectionInfo('scheduler_competitor', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'scheduler_competitor');
    $transaction = $other->startTransaction();
    $query = $other->select('operating_seats', 's')->fields('s')->condition('seat', 'steward');
    $query->forUpdate();
    $query->execute()->fetchAssoc();
    try {
      $db->query("SET lock_timeout = '100ms'");
      try {
        $this->scheduler()->tick($this->routines());
        $this->fail('A claim worker must exclude the scheduler.');
      }
      catch (DatabaseExceptionWrapper $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      $this->assertSame([], $this->rows());
      $this->assertFalse($this->cursor());
      IntakeTransaction::commit($transaction);
      $this->scheduler()->tick($this->routines());
      $this->assertCount(1, $this->rows());
    }
    finally {
      $db->query("SET lock_timeout = '0'");
      Database::closeConnection('default', 'scheduler_competitor');
      Database::removeConnection('scheduler_competitor');
    }
  }

  /**
   * Moving a routine to a new seat still locks the old queued population.
   */
  public function testOperatingSchedulerSeatReassignment(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Independent writer timeout requires PostgreSQL.');
    }
    $this->scheduler()->tick($this->routines());
    $before = $this->rows();
    $cursor = $this->cursor();
    $routines = $this->routines();
    $routines['daily']['seat'] = 'intake';
    $this->now += 86400;
    Database::addConnectionInfo('former_seat', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'former_seat');
    $transaction = $other->startTransaction();
    $query = $other->select('operating_seats', 's')->fields('s')->condition('seat', 'steward');
    $query->forUpdate();
    $query->execute()->fetchAssoc();
    try {
      $db->query("SET lock_timeout = '100ms'");
      try {
        $this->scheduler()->tick($routines);
        $this->fail('The former seat must still exclude coalescing.');
      }
      catch (DatabaseExceptionWrapper $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      $this->assertSame($before, $this->rows());
      $this->assertSame($cursor, $this->cursor());
      IntakeTransaction::commit($transaction);
      $this->scheduler()->tick($routines);
      $rows = $this->rows();
      $this->assertSame(['skipped', 'queued'], array_column($rows, 'status'));
      $this->assertSame(['steward', 'intake'], array_column($rows, 'seat'));
    }
    finally {
      $db->query("SET lock_timeout = '0'");
      Database::closeConnection('default', 'former_seat');
      Database::removeConnection('former_seat');
    }
  }

  /**
   * Reads the complete ordered queue for rollback comparison.
   */
  private function rows(): array {
    return $this->container->get('database')->select('operating_queue', 'r')->fields('r')->orderBy('scheduled_at')->orderBy('id')->execute()->fetchAll((enum_exists(FetchAs::class) ? FetchAs::Associative : \PDO::FETCH_ASSOC));
  }

  /**
   * Reads the durable cursor, preserving absence.
   */
  private function cursor(): int|false {
    $value = $this->container->get('database')->select('operating_clock', 'c')->fields('c', ['through'])->condition('id', 1)->execute()->fetchField();
    return $value === FALSE ? FALSE : (int) $value;
  }

  /**
   * One synthetic daily schedule at midnight UTC.
   */
  private function routines(): array {
    return [
      'daily' => [
        'seat' => 'steward',
        'timezone' => 'UTC',
        'weekdays' => range(1, 7),
        'hours' => [0],
        'minutes' => [0],
      ],
    ];
  }

  /**
   * Real transaction locks shared by scheduler and workers.
   */
  private function scheduler(): OperatingRunScheduler {
    $db = $this->container->get('database');
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(fn(): int => $this->now);
    $lock = function (string $key) use ($db): void {
      $this->locked[] = $key;
      $query = $db->select('operating_seats', 's')->fields('s')->condition('seat', $key);
      $query->forUpdate();
      if (!$query->execute()->fetchAssoc()) {
        throw new \LogicException('Missing installed lock.');
      }
    };
    return new OperatingRunScheduler($db, $clock, 'operating_queue', 'operating_clock',
      function () use ($lock, $db): void {
        $lock('scheduler');
        if ($this->commitFails) {
          $db->insert('scheduler_child')->fields(['id' => 99])->execute();
        }
      }, $lock, $this->sequence);
  }

}
