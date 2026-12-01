<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\OperatingRunQueue;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies durable queue claims with real SQL and transactional evidence.
 *
 * Failure modes: concurrent claims, expired/stolen lease, changed credential,
 * altered/unread context, exhausted read/attempt budgets, required evidence
 * outage, deferred commit failure and enclosing caller rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialOperatingRunQueueTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'agency', 'agency_commercial'];

  /**
   * Synthetic authorized credential selected by the adapter.
   */
  private array $identity = ['seat' => 'steward', 'id' => 17];

  /**
   * Controllable current time.
   */
  private int $now = 1800000000;

  /**
   * Required evidence failure injection.
   */
  private bool $evidenceFails = FALSE;

  /**
   * Commit-only failure injection.
   */
  private bool $commitFails = FALSE;

  /**
   * Revokes the credential while obtaining its seat lock.
   */
  private bool $revokeOnLock = FALSE;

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
    $db->schema()->createTable('operating_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'run_id' => ['type' => 'int', 'not null' => TRUE],
        'attempt' => ['type' => 'int', 'not null' => TRUE],
        'outcome' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'digest' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $db->insert('operating_queue')->fields([
      'routine' => 'daily',
      'seat' => 'steward',
      'scheduled_at' => $this->now,
      'available_at' => $this->now,
      'created' => $this->now,
      'changed' => $this->now,
    ])->execute();
  }

  /**
   * Claims serialize; exact completion retries preserve one result and audit.
   */
  public function testOperatingQueueClaimAndCompletion(): void {
    $queue = $this->queue();
    $run = $queue->claim();
    $this->assertSame(1, $run['attempt']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $run['lease']);
    $this->assertNotSame($run['lease'], $this->row()['lease_hash']);
    $this->assertNull($queue->claim());
    $queue->context($run['id'], $run['lease'], []);
    $queue->complete($run['id'], $run['lease'], $this->draft(), []);
    $receipt = $this->row();
    $queue->complete($run['id'], $run['lease'], $this->draft(), []);
    $this->assertSame($receipt, $this->row());
    $this->assertSame('succeeded', $receipt['status']);
    $this->assertSame(3, $this->evidenceCount());
    $this->assertStringNotContainsString($run['lease'], json_encode($this->row(), JSON_THROW_ON_ERROR));
  }

  /**
   * Reclaimed attempts reject the old worker and any foreign credential.
   */
  public function testOperatingQueueLeaseAndCredential(): void {
    $queue = $this->queue();
    $old = $queue->claim();
    $this->now += OperatingRunQueue::LEASE_SECONDS;
    $run = $queue->claim();
    $this->assertSame(2, $run['attempt']);
    $this->assertNotSame($old['lease'], $run['lease']);
    foreach ([
      [$old['lease'], 17, 'steward'],
      [$run['lease'], 18, 'steward'],
      [$run['lease'], 17, 'intake'],
    ] as [$lease, $id, $seat]) {
      $this->identity = ['seat' => $seat, 'id' => $id];
      try {
        $queue->context($run['id'], $lease, []);
        $this->fail('An old or foreign credential must not use this claim.');
      }
      catch (AccessDeniedHttpException) {
        $this->assertSame(0, (int) $this->row()['context_reads']);
      }
    }
    $this->identity = ['seat' => 'steward', 'id' => 17];
    $this->revokeOnLock = TRUE;
    try {
      $queue->context($run['id'], $run['lease'], []);
      $this->fail('Authorization must be current after waiting for the lock.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(0, (int) $this->row()['context_reads']);
    }
  }

  /**
   * Expired workers refuse all mutations before another worker reclaims them.
   */
  public function testOperatingQueueUnreclaimedExpiry(): void {
    $queue = $this->queue();
    $run = $queue->claim();
    $queue->context($run['id'], $run['lease'], []);
    $this->now = $run['lease_until'];
    $receipt = $this->row();
    $evidence = $this->evidenceCount();
    foreach (['context', 'complete', 'fail'] as $operation) {
      try {
        match ($operation) {
          'context' => $queue->context($run['id'], $run['lease'], []),
          'complete' => $queue->complete($run['id'], $run['lease'], $this->draft(), []),
          'fail' => $queue->fail($run['id'], $run['lease'], 'timeout'),
        };
        $this->fail('Expired workers cannot mutate an unreclaimed attempt.');
      }
      catch (\LogicException $error) {
        $this->assertStringContainsString('lease is no longer active', $error->getMessage());
        $this->assertSame($receipt, $this->row());
        $this->assertSame($evidence, $this->evidenceCount());
      }
    }
  }

  /**
   * Only the disclosed bounded context can produce a result.
   */
  public function testOperatingQueueContextBindingAndBudget(): void {
    $queue = $this->queue();
    $run = $queue->claim();
    try {
      $queue->complete($run['id'], $run['lease'], $this->draft(), []);
      $this->fail('An unread context cannot be submitted.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('context', $error->getMessage());
    }
    $this->assertSame([], $queue->context($run['id'], $run['lease'], []));
    $receipt = $this->row();
    $evidence = $this->evidenceCount();
    try {
      $queue->context($run['id'], $run['lease'], ['changed' => TRUE]);
      $this->fail('A changed context must refuse before the read budget is used.');
    }
    catch (\LogicException) {
      $this->assertSame($receipt, $this->row());
      $this->assertSame($evidence, $this->evidenceCount());
    }
    for ($n = 1; $n < 4; $n++) {
      $this->assertSame([], $queue->context($run['id'], $run['lease'], []));
    }
    foreach ([[], ['changed' => TRUE], ['oversized' => str_repeat('x', 32768)]] as $context) {
      try {
        $queue->context($run['id'], $run['lease'], $context);
        $this->fail('Changed, oversized or exhausted context must refuse.');
      }
      catch (\LogicException) {
        $this->assertSame(4, (int) $this->row()['context_reads']);
      }
    }
    try {
      $queue->complete($run['id'], $run['lease'], $this->draft(), ['changed' => TRUE]);
      $this->fail('The completed draft must bind the original context.');
    }
    catch (\LogicException) {
      $this->assertSame('running', $this->row()['status']);
    }
  }

  /**
   * Retries are delayed, finite, and cannot rewrite the recorded failure.
   */
  public function testOperatingQueueRetryBounds(): void {
    $queue = $this->queue();
    for ($attempt = 1; $attempt <= OperatingRunQueue::MAX_ATTEMPTS; $attempt++) {
      $run = $queue->claim();
      $this->assertSame($attempt, $run['attempt']);
      $queue->fail($run['id'], $run['lease'], 'timeout');
      $receipt = $this->row();
      $queue->fail($run['id'], $run['lease'], 'timeout');
      $this->assertSame($receipt, $this->row());
      $this->assertNull($queue->claim());
      $this->now += 1000;
    }
    $this->assertNull($queue->claim());
    $this->assertSame('failed', $this->row()['status']);
    $this->assertSame(6, $this->evidenceCount());
  }

  /**
   * Final lease expiry is committed even when claim returns no new work.
   */
  public function testOperatingQueueExpiredAttemptLimit(): void {
    $queue = $this->queue();
    for ($attempt = 1; $attempt <= OperatingRunQueue::MAX_ATTEMPTS; $attempt++) {
      $this->assertSame($attempt, $queue->claim()['attempt']);
      $this->now += OperatingRunQueue::LEASE_SECONDS;
    }
    $this->assertNull($queue->claim());
    $this->assertSame('failed', $this->row()['status']);
    $this->assertSame('lease_expired', $this->row()['failure_code']);
    $this->assertSame(6, $this->evidenceCount());
    $this->assertFalse($this->container->get('database')->inTransaction());
  }

  /**
   * Required evidence failures roll back claim/context/completion/failure.
   */
  public function testOperatingQueueRequiredEvidenceRollback(): void {
    $this->mutationFailures(FALSE);
  }

  /**
   * Deferred commit failure cannot return a lease or successful result.
   */
  public function testOperatingQueueCommitFailureRecovery(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred foreign keys require PostgreSQL.');
    }
    $db->query('CREATE TABLE {operating_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {operating_child} (id integer REFERENCES {operating_parent} (id) DEFERRABLE INITIALLY DEFERRED)');
    try {
      $this->mutationFailures(TRUE);
    }
    finally {
      $db->schema()->dropTable('operating_child');
      $db->schema()->dropTable('operating_parent');
    }
  }

  /**
   * Completion stays inside an enclosing caller rollback boundary.
   */
  public function testOperatingQueueEnclosingRollback(): void {
    $db = $this->container->get('database');
    $tx = $db->startTransaction();
    $queue = $this->queue();
    $run = $queue->claim();
    $queue->context($run['id'], $run['lease'], []);
    $queue->complete($run['id'], $run['lease'], $this->draft(), []);
    $this->assertSame('succeeded', $this->row()['status']);
    IntakeTransaction::rollBack($db, $tx);
    $this->assertSame('queued', $this->row()['status']);
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * Independent workers cannot cross the seat serialization lock.
   */
  public function testOperatingQueueIndependentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Independent writer timeout requires PostgreSQL.');
    }
    Database::addConnectionInfo('operating_competitor', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'operating_competitor');
    $tx = $other->startTransaction();
    $lock = $other->select('operating_seats', 's')->fields('s')->condition('seat', 'steward');
    $lock->forUpdate();
    $lock->execute()->fetchAssoc();
    try {
      $db->query("SET lock_timeout = '100ms'");
      try {
        $this->queue()->claim();
        $this->fail('Concurrent worker must wait for the seat lock.');
      }
      catch (DatabaseExceptionWrapper $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      $this->assertSame('queued', $this->row()['status']);
      IntakeTransaction::commit($tx);
      $this->assertSame(1, $this->queue()->claim()['attempt']);
    }
    finally {
      $db->query("SET lock_timeout = '0'");
      Database::closeConnection('default', 'operating_competitor');
      Database::removeConnection('operating_competitor');
    }
  }

  /**
   * An older caller snapshot must not replace another worker's live lease.
   */
  public function testOperatingQueueCurrentClaimSnapshot(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'mysql') {
      $this->markTestSkipped('MySQL current locking reads are qualified separately.');
    }
    Database::addConnectionInfo('queue_snapshot', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'queue_snapshot');
    try {
      foreach ([FALSE, TRUE] as $terminal) {
        $db->update('operating_queue')->fields([
          'status' => $terminal ? 'running' : 'queued',
          'attempts' => $terminal ? OperatingRunQueue::MAX_ATTEMPTS : 0,
          'lease_until' => $this->now - 1,
        ])->execute();
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $transaction = $db->startTransaction();
        $this->row();
        $competing = $this->queue($other)->claim();
        $current = $other->select('operating_queue', 'r')->fields('r')->execute()->fetchAssoc();
        $evidence = (int) $other->select('operating_evidence')->countQuery()->execute()->fetchField();
        try {
          $this->assertNull($this->queue()->claim(), 'A stale snapshot must not replace a current claim.');
          $this->assertSame($current, $other->select('operating_queue', 'r')->fields('r')->execute()->fetchAssoc());
          $this->assertSame($evidence, (int) $other->select('operating_evidence')->countQuery()->execute()->fetchField());
          $this->assertSame($terminal, $competing === NULL);
          IntakeTransaction::commit($transaction);
          $this->assertSame($current, $this->row());
        }
        finally {
          IntakeTransaction::rollBack($db, $transaction);
        }
      }
    }
    finally {
      Database::closeConnection('default', 'queue_snapshot');
      Database::removeConnection('queue_snapshot');
    }
  }

  /**
   * An earlier running snapshot cannot change a completed reviewed result.
   */
  public function testOperatingQueueCurrentOwnedSnapshot(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'mysql') {
      $this->markTestSkipped('MySQL current locking reads are qualified separately.');
    }
    Database::addConnectionInfo('queue_snapshot', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'queue_snapshot');
    try {
      foreach (['context', 'complete', 'fail'] as $operation) {
        $db->update('operating_queue')->fields([
          'status' => 'queued',
          'attempts' => 0,
          'available_at' => $this->now,
          'context_hash' => '',
          'context_reads' => 0,
          'result_hash' => '',
          'review_status' => 'pending',
          'reviewer' => 0,
        ])->execute();
        $queue = $this->queue();
        $run = $queue->claim();
        $queue->context($run['id'], $run['lease'], []);
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $transaction = $db->startTransaction();
        $this->assertSame('running', $this->row()['status']);
        $this->queue($other)->complete($run['id'], $run['lease'], $this->draft(), []);
        $other->update('operating_queue')->fields(['review_status' => 'reviewed', 'reviewer' => 33])->execute();
        $current = $other->select('operating_queue', 'r')->fields('r')->execute()->fetchAssoc();
        $evidence = (int) $other->select('operating_evidence')->countQuery()->execute()->fetchField();
        try {
          try {
            match ($operation) {
              'context' => $queue->context($run['id'], $run['lease'], []),
              'complete' => $queue->complete($run['id'], $run['lease'], array_replace($this->draft(), ['summary' => 'Changed result']), []),
              'fail' => $queue->fail($run['id'], $run['lease'], 'timeout'),
            };
            $this->fail('An older snapshot must not change a reviewed result.');
          }
          catch (\LogicException $error) {
            $this->assertSame('The operating run lease is no longer active.', $error->getMessage());
          }
          IntakeTransaction::commit($transaction);
          $this->assertSame($current, $this->row());
          $this->assertSame($evidence, $this->evidenceCount());
        }
        finally {
          IntakeTransaction::rollBack($db, $transaction);
        }
      }
    }
    finally {
      Database::closeConnection('default', 'queue_snapshot');
      Database::removeConnection('queue_snapshot');
    }
  }

  /**
   * Exercises every mutation against the same real SQL failure boundary.
   */
  private function mutationFailures(bool $commit): void {
    $queue = $this->queue();
    $db = $this->container->get('database');
    foreach (['claim', 'context', 'complete', 'fail'] as $operation) {
      $db->update('operating_queue')->fields([
        'status' => 'queued',
        'attempts' => 0,
        'context_hash' => '',
        'context_reads' => 0,
        'available_at' => $this->now,
      ])->execute();
      $run = $operation === 'claim' ? NULL : $queue->claim();
      if ($operation === 'complete') {
        $queue->context($run['id'], $run['lease'], []);
      }
      $before = $this->row();
      $evidence = $this->evidenceCount();
      $this->evidenceFails = !$commit;
      $this->commitFails = $commit;
      try {
        match ($operation) {
          'claim' => $queue->claim(),
          'context' => $queue->context($run['id'], $run['lease'], []),
          'complete' => $queue->complete($run['id'], $run['lease'], $this->draft(), []),
          'fail' => $queue->fail($run['id'], $run['lease'], 'timeout'),
        };
        $this->fail('Mutation must not succeed through required evidence failure.');
      }
      catch (\Exception $error) {
        if ($commit) {
          $this->assertStringContainsString('operating_child', $error->getMessage());
        }
        else {
          $this->assertSame('Required evidence is unavailable.', $error->getMessage());
        }
        $this->assertSame($before, $this->row());
        $this->assertSame($evidence, $this->evidenceCount());
        $this->assertFalse($db->inTransaction());
      }
      finally {
        $this->evidenceFails = $this->commitFails = FALSE;
      }
    }
  }

  /**
   * Returns the stored queue receipt.
   */
  private function row(): array {
    return $this->container->get('database')->select('operating_queue', 'r')->fields('r')->execute()->fetchAssoc();
  }

  /**
   * Counts committed local evidence rows.
   */
  private function evidenceCount(): int {
    return (int) $this->container->get('database')->select('operating_evidence')->countQuery()->execute()->fetchField();
  }

  /**
   * Valid bounded recommendation with no business execution.
   */
  private function draft(): array {
    return [
      'summary' => 'Synthetic review',
      'findings' => [],
      'did' => ['Reviewed context'],
      'skipped' => [],
      'could_not_verify' => [],
    ];
  }

  /**
   * Real row lock, current credential and transactional evidence adapters.
   */
  private function queue(?Connection $db = NULL): OperatingRunQueue {
    $db ??= $this->container->get('database');
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(fn(): int => $this->now);
    return new OperatingRunQueue($db, $clock, 'operating_queue', fn(): array => $this->identity,
      function (string $seat) use ($db): void {
        $query = $db->select('operating_seats', 's')->fields('s')->condition('seat', $seat);
        $query->forUpdate();
        if (!$query->execute()->fetchAssoc()) {
          throw new \LogicException('Seat lock is not installed.');
        }
        if ($this->revokeOnLock) {
          $this->identity['id'] = 0;
        }
      },
      function (int $id, int $attempt, string $outcome, string $hash) use ($db): void {
        $db->insert('operating_evidence')->fields([
          'run_id' => $id,
          'attempt' => $attempt,
          'outcome' => $outcome,
          'digest' => $hash,
        ])->execute();
        if ($this->evidenceFails) {
          throw new \RuntimeException('Required evidence is unavailable.');
        }
        if ($this->commitFails) {
          $db->insert('operating_child')->fields(['id' => 99])->execute();
        }
      },
    );
  }

}
