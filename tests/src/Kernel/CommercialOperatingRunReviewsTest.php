<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\OperatingRunReviews;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Qualifies current review authority, exact decisions and atomic evidence.
 *
 * Failure modes: unauthorized reads, exposed leases, stale result hashes,
 * unfinished results, conflicting replay, changed reviewer while waiting,
 * competing writers, evidence outages, commit failure and enclosing rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialOperatingRunReviewsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'agency', 'agency_commercial'];

  /**
   * Current authorized operator, never selected by request input.
   */
  private int $actor = 17;

  /**
   * Controllable clock.
   */
  private int $now = 1800000000;

  /**
   * Failure injected after local evidence is written.
   */
  private bool $evidenceFails = FALSE;

  /**
   * Deferred commit failure injection.
   */
  private bool $commitFails = FALSE;

  /**
   * Current authority is withdrawn while acquiring the review lock.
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
    $db->schema()->createTable('review_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'run_id' => ['type' => 'int', 'not null' => TRUE],
        'decision' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE],
        'digest' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->insert(1);
  }

  /**
   * Every read requires current authority and omits worker credentials.
   */
  public function testOperatingReviewsReadsAndDenial(): void {
    $reviews = $this->reviews();
    foreach (['listing', 'lastSuccess', 'get'] as $method) {
      $this->actor = 0;
      try {
        $reviews->$method(...($method === 'get' ? [1] : []));
        $this->fail('Read must reject a missing current reviewer.');
      }
      catch (AccessDeniedHttpException) {
        $this->assertSame(0, $this->evidenceCount());
      }
    }
    $this->actor = 17;
    $row = $reviews->get(1);
    $this->assertArrayNotHasKey('lease_hash', $row);
    $this->assertArrayNotHasKey('claimant', $row);
    $this->assertSame('Synthetic recommendation.', $row['draft']);
    for ($id = 2; $id <= 105; $id++) {
      $this->insert($id);
    }
    $this->assertCount(100, $reviews->listing());
    $this->assertSame(105, (int) $reviews->listing()[0]['id']);
    $this->assertArrayNotHasKey('draft', $reviews->listing()[0]);
    $db = $this->container->get('database');
    $db->update('operating_queue')->fields(['status' => 'failed', 'finished_at' => $this->now + 999])->condition('id', 105)->execute();
    $this->assertSame($this->now + 104, (int) $reviews->lastSuccess()['daily']);
    $this->expectException(NotFoundHttpException::class);
    $reviews->get(999);
  }

  /**
   * Exact replay succeeds once; changed actor or decision cannot overwrite it.
   */
  public function testOperatingReviewsExactDecision(): void {
    $reviews = $this->reviews();
    $hash = hash('sha256', 'Synthetic recommendation.');
    $reviews->decide(1, $hash, 'reviewed');
    $before = $this->row();
    $this->now++;
    $reviews->decide(1, $hash, 'reviewed');
    $this->assertSame($before, $this->row());
    $this->assertSame('reviewed', $before['review_status']);
    $this->assertSame(17, (int) $before['reviewer']);
    $this->assertSame(1, $this->evidenceCount());
    foreach ([[17, 'dismissed'], [18, 'reviewed']] as [$actor, $decision]) {
      $this->actor = $actor;
      try {
        $reviews->decide(1, $hash, $decision);
        $this->fail('A decided recommendation is immutable.');
      }
      catch (\LogicException) {
        $this->assertSame($before, $this->row());
        $this->assertSame(1, $this->evidenceCount());
      }
    }
    $this->insert(2);
    $reviews->decide(2, $hash, 'dismissed');
    $this->assertSame('dismissed', $reviews->get(2)['review_status']);
  }

  /**
   * Stale, unfinished, unauthorized and malformed decisions leave no writes.
   */
  public function testOperatingReviewsDecisionDenials(): void {
    $db = $this->container->get('database');
    foreach (['hash', 'unfinished', 'decision', 'denied', 'revoked'] as $case) {
      $this->actor = $case === 'denied' ? 0 : 17;
      $this->revokeOnLock = $case === 'revoked';
      $db->update('operating_queue')->fields(['status' => $case === 'unfinished' ? 'running' : 'succeeded'])->execute();
      $before = $this->row();
      try {
        $this->reviews()->decide(1, $case === 'hash' ? '' : hash('sha256', 'Synthetic recommendation.'), $case === 'decision' ? 'approved' : 'reviewed');
        $this->fail('Invalid or unauthorized decision must fail.');
      }
      catch (\LogicException | AccessDeniedHttpException) {
        $this->assertSame($before, $this->row());
        $this->assertSame(0, $this->evidenceCount());
      }
    }
  }

  /**
   * Required evidence and state are rolled back together on failure.
   */
  public function testOperatingReviewsEvidenceFailure(): void {
    $before = $this->row();
    $this->evidenceFails = TRUE;
    try {
      $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
      $this->fail('Evidence failure must propagate.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Required evidence unavailable.', $error->getMessage());
    }
    $this->assertSame($before, $this->row());
    $this->assertSame(0, $this->evidenceCount());
    $this->evidenceFails = FALSE;
    $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * A caller's enclosing rollback still owns the complete decision and audit.
   */
  public function testOperatingReviewsEnclosingRollback(): void {
    $db = $this->container->get('database');
    $before = $this->row();
    $transaction = $db->startTransaction();
    $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
    $this->assertSame('reviewed', $this->row()['review_status']);
    IntakeTransaction::rollBack($db, $transaction);
    $this->assertSame($before, $this->row());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * Commit failures must reach the caller before any successful response.
   */
  public function testOperatingReviewsCommitFailure(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred foreign keys require PostgreSQL.');
    }
    $db->query('CREATE TABLE {review_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {review_child} (id integer REFERENCES {review_parent} (id) DEFERRABLE INITIALLY DEFERRED)');
    $before = $this->row();
    $this->commitFails = TRUE;
    try {
      try {
        $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
        $this->fail('Deferred failure must reach the caller.');
      }
      catch (\Exception $error) {
        $this->assertStringContainsString('review_child', $error->getMessage());
      }
      $this->assertSame($before, $this->row());
      $this->assertSame(0, $this->evidenceCount());
      $this->assertFalse($db->inTransaction());
      $this->commitFails = FALSE;
      $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
      $this->assertSame(1, $this->evidenceCount());
    }
    finally {
      $db->schema()->dropTable('review_child');
      $db->schema()->dropTable('review_parent');
    }
  }

  /**
   * A competing decision cannot pass the real row lock.
   */
  public function testOperatingReviewsIndependentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Independent writer timeout requires PostgreSQL.');
    }
    Database::addConnectionInfo('review_competitor', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'review_competitor');
    $transaction = $other->startTransaction();
    $query = $other->select('operating_queue', 'r')->fields('r')->condition('id', 1);
    $query->forUpdate();
    $query->execute()->fetchAssoc();
    try {
      $db->query("SET lock_timeout = '100ms'");
      try {
        $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
        $this->fail('Concurrent decision must wait.');
      }
      catch (DatabaseExceptionWrapper $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      $this->assertSame('pending', $this->row()['review_status']);
      $this->assertSame(0, $this->evidenceCount());
      IntakeTransaction::commit($transaction);
      $this->reviews()->decide(1, hash('sha256', 'Synthetic recommendation.'), 'reviewed');
      $this->assertSame('reviewed', $this->row()['review_status']);
    }
    finally {
      $db->query("SET lock_timeout = '0'");
      Database::closeConnection('default', 'review_competitor');
      Database::removeConnection('review_competitor');
    }
  }

  /**
   * Stores a completed synthetic recommendation with private worker material.
   */
  private function insert(int $id): void {
    $this->container->get('database')->insert('operating_queue')->fields([
      'routine' => 'daily',
      'seat' => 'steward',
      'scheduled_at' => $this->now + $id,
      'status' => 'succeeded',
      'available_at' => $this->now,
      'created' => $this->now,
      'changed' => $this->now,
      'draft' => 'Synthetic recommendation.',
      'result_hash' => hash('sha256', 'Synthetic recommendation.'),
      'finished_at' => $this->now + $id,
      'claimant' => 999,
      'lease_hash' => hash('sha256', 'Synthetic private worker lease.'),
    ])->execute();
  }

  /**
   * Reads the receipt without applying a projection.
   */
  private function row(): array {
    return $this->container->get('database')->select('operating_queue', 'r')->fields('r')->condition('id', 1)->execute()->fetchAssoc();
  }

  /**
   * Counts durable transactional evidence.
   */
  private function evidenceCount(): int {
    return (int) $this->container->get('database')->select('review_evidence')->countQuery()->execute()->fetchField();
  }

  /**
   * Uses real storage and current authority with injectable boundary failures.
   */
  private function reviews(): OperatingRunReviews {
    $db = $this->container->get('database');
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(fn(): int => $this->now);
    return new OperatingRunReviews($db, $clock, 'operating_queue', fn(): int => $this->actor,
      function (int $id): void {
        if ($this->revokeOnLock) {
          $this->actor = 0;
        }
      },
      function (int $id, string $decision, string $hash) use ($db): void {
        $db->insert('review_evidence')->fields(['run_id' => $id, 'decision' => $decision, 'digest' => $hash])->execute();
        if ($this->evidenceFails) {
          throw new \RuntimeException('Required evidence unavailable.');
        }
        if ($this->commitFails) {
          $db->insert('review_child')->fields(['id' => 99])->execute();
        }
      },
    );
  }

}
