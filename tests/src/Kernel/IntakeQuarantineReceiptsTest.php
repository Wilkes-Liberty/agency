<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_intake\QuarantineReceipts;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Real receipt storage, release ownership and transactional intent.
 *
 * Failure modes: forged release on edit, premature draft release, denied
 * operator, duplicate intent, evidence outage and deferred commit failure.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeQuarantineReceiptsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'entity_test', 'agency', 'agency_intake', 'agency_quarantine_test'];

  /**
   * Current host permission decision.
   */
  private bool $permitted = TRUE;

  /**
   * Required evidence failure injected after intent insertion.
   */
  private bool $evidenceUnavailable = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
    foreach (['quarantine_intent', 'quarantine_evidence'] as $table) {
      $this->container->get('database')->schema()->createTable($table, [
        'fields' => ['receipt_id' => ['type' => 'int', 'not null' => TRUE]],
        'primary key' => ['receipt_id'],
      ]);
    }
  }

  /**
   * Edits cannot forge release or remove the original quarantine timestamp.
   */
  public function testQuarantineClassificationPreservesStoredState(): void {
    $receipt = EntityTest::create(['name' => 'Synthetic receipt']);
    $this->store()->classify($receipt, TRUE, TRUE);
    $this->assertSame('quarantined', $receipt->get('intake_state')->value);
    $receipt->save();
    $timestamp = $receipt->get('intake_quarantined_at')->value;
    $transaction = $this->container->get('database')->startTransaction();
    $receipt->set('intake_state', 'released')->set('intake_quarantined_at', NULL);
    $this->store()->classify($receipt, FALSE, FALSE);
    $receipt->save();
    TransactionScope::commit($transaction);
    $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
    $this->assertSame((int) $timestamp, (int) $this->fresh($receipt)->get('intake_quarantined_at')->value);
  }

  /**
   * Drafts classify on completion and cannot be released while unfinished.
   */
  public function testQuarantineDraftCompletionAndReleaseGuard(): void {
    $receipt = EntityTest::create(['name' => 'Synthetic draft', 'in_draft' => TRUE]);
    $this->store()->classify($receipt, TRUE, TRUE);
    $receipt->save();
    $this->assertSame('received', $receipt->get('intake_state')->value);
    $this->assertFalse($this->store()->release((int) $receipt->id()));
    $transaction = $this->container->get('database')->startTransaction();
    $receipt->set('in_draft', FALSE);
    $this->store()->classify($receipt, TRUE, TRUE);
    $receipt->save();
    TransactionScope::commit($transaction);
    $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
  }

  /**
   * Current denial writes nothing; an authorized replay creates no new intent.
   */
  public function testQuarantineReleasePermissionAndReplay(): void {
    $receipt = $this->receipt();
    $this->permitted = FALSE;
    try {
      $this->store()->release((int) $receipt->id());
      $this->fail('Current permission is required.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
    }
    $this->assertSame(0, $this->rows('quarantine_intent'));
    $this->permitted = TRUE;
    $this->assertTrue($this->store()->release((int) $receipt->id()));
    $this->assertFalse($this->store()->release((int) $receipt->id()));
    $this->assertSame('released', $this->fresh($receipt)->get('intake_state')->value);
    $this->assertSame(1, $this->rows('quarantine_intent'));
    $this->assertSame(1, $this->rows('quarantine_evidence'));
  }

  /**
   * An evidence outage rolls back release, its intent and cached state.
   */
  public function testQuarantineEvidenceFailureRollsBackReceiptAndIntent(): void {
    $receipt = $this->receipt();
    $this->evidenceUnavailable = TRUE;
    try {
      $this->store()->release((int) $receipt->id());
      $this->fail('A failed evidence write cannot release the receipt.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Synthetic evidence outage.', $error->getMessage());
    }
    $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
    $this->assertSame(0, $this->rows('quarantine_intent'));
    $this->assertFalse($this->container->get('database')->inTransaction());
  }

  /**
   * A deferred PostgreSQL failure cannot report success or cache a release.
   */
  public function testQuarantineDeferredCommitFailureRecovers(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred commit constraints require PostgreSQL.');
    }
    $db->schema()->createTable('quarantine_parent', [
      'fields' => ['id' => ['type' => 'int', 'not null' => TRUE]],
      'primary key' => ['id'],
    ]);
    $db->query('ALTER TABLE {quarantine_evidence} ADD CONSTRAINT deferred_quarantine FOREIGN KEY (receipt_id) REFERENCES {quarantine_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    $receipt = $this->receipt();
    try {
      $this->store()->release((int) $receipt->id());
      $this->fail('A failed commit cannot return a successful release.');
    }
    catch (\Exception) {
      $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
      $this->assertSame(0, $this->rows('quarantine_intent'));
      $this->assertFalse($db->inTransaction());
    }
    $db->query('ALTER TABLE {quarantine_evidence} DROP CONSTRAINT deferred_quarantine');
    $this->assertTrue($this->store()->release((int) $receipt->id()));
  }

  /**
   * An independent writer cannot release the same locked receipt concurrently.
   */
  public function testQuarantineIndependentWriterLock(): void {
    $receipt = $this->receipt();
    $db = $this->container->get('database');
    Database::addConnectionInfo('quarantine_locker', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'quarantine_locker');
    $transaction = $other->startTransaction();
    $query = $other->select('entity_test', 'r')->fields('r', ['id'])->condition('id', $receipt->id());
    $query->forUpdate();
    $query->execute()->fetchField();
    $pgsql = $db->driver() === 'pgsql';
    $db->query($pgsql ? "SET lock_timeout = '100ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    try {
      $this->store()->release((int) $receipt->id());
      $this->fail('Release must wait for the independent writer.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame(0, $this->rows('quarantine_intent'));
      $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
    }
    finally {
      $transaction->rollBack();
      $db->query($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
      Database::closeConnection('default', 'quarantine_locker');
      Database::removeConnection('quarantine_locker');
    }
    $this->assertTrue($this->store()->release((int) $receipt->id()));
  }

  /**
   * A provisional enclosing transaction cannot produce a release receipt.
   */
  public function testQuarantineOuterTransactionRefusesRelease(): void {
    $receipt = $this->receipt();
    $transaction = $this->container->get('database')->startTransaction();
    try {
      $this->store()->release((int) $receipt->id());
      $this->fail('Release must own its commit.');
    }
    catch (\LogicException $error) {
      $this->assertSame('Quarantine release requires an independent transaction.', $error->getMessage());
      $this->assertSame('quarantined', $this->fresh($receipt)->get('intake_state')->value);
      $this->assertSame(0, $this->rows('quarantine_intent'));
    }
    finally {
      $transaction->rollBack();
    }
  }

  /**
   * A draft cycle cannot renew the timestamp of an existing quarantine.
   */
  public function testQuarantineDraftCyclePreservesQuarantine(): void {
    $this->draftCycle('quarantined');
  }

  /**
   * A draft cycle cannot re-quarantine a receipt that was already released.
   */
  public function testQuarantineDraftCyclePreservesRelease(): void {
    $this->draftCycle('released');
  }

  /**
   * Exercises two real saves through the classification seam.
   */
  private function draftCycle(string $state): void {
    $receipt = EntityTest::create([
      'name' => 'Synthetic historic receipt',
      'intake_state' => $state,
      'intake_quarantined_at' => 123,
    ]);
    $receipt->save();
    foreach ([TRUE, FALSE] as $draft) {
      $transaction = $this->container->get('database')->startTransaction();
      $receipt->set('in_draft', $draft);
      $this->store()->classify($receipt, TRUE, TRUE);
      $receipt->save();
      TransactionScope::commit($transaction);
    }
    $this->assertSame($state, $this->fresh($receipt)->get('intake_state')->value);
    $this->assertSame(123, (int) $this->fresh($receipt)->get('intake_quarantined_at')->value);
  }

  /**
   * Creates a real quarantined receipt.
   */
  private function receipt(): ContentEntityInterface {
    $receipt = EntityTest::create(['name' => 'Synthetic receipt', 'intake_state' => 'quarantined']);
    $receipt->save();
    return $receipt;
  }

  /**
   * Reads through the actual entity storage without retained cache.
   */
  private function fresh(ContentEntityInterface $receipt): ContentEntityInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('entity_test')->loadUnchanged($receipt->id());
    if (!$stored instanceof ContentEntityInterface) {
      throw new \LogicException('Expected a stored content receipt.');
    }
    return $stored;
  }

  /**
   * Counts durable rows, not callback invocations.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * Explicitly maps an installed synthetic receipt and local intent writer.
   */
  private function store(): QuarantineReceipts {
    $db = $this->container->get('database');
    return new QuarantineReceipts($db, $this->container->get('entity_type.manager'), $this->container->get('datetime.time'), 'entity_test', [
      'draft' => 'in_draft',
      'state' => 'intake_state',
      'timestamp' => 'intake_quarantined_at',
    ], fn(): bool => $this->permitted, function (ContentEntityInterface $receipt) use ($db): void {
      $this->assertTrue($db->inTransaction());
      $db->insert('quarantine_intent')->fields(['receipt_id' => (int) $receipt->id()])->execute();
    }, function (ContentEntityInterface $receipt) use ($db): void {
      if ($this->evidenceUnavailable) {
        throw new \RuntimeException('Synthetic evidence outage.');
      }
      $db->insert('quarantine_evidence')->fields(['receipt_id' => (int) $receipt->id()])->execute();
    });
  }

}
