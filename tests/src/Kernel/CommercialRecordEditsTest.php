<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\RecordEdits;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\entity_test\Entity\EntityTestRev;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Real revision edits fail closed on stale, denied and partial writes.
 *
 * Failure cases defined before implementation: stale revision, protected field,
 * revoked authority, missing records, failed evidence or deferred commits,
 * cached observations, independent writers and nested caller rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialRecordEditsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'entity_test', 'agency', 'agency_commercial'];

  /**
   * Current authorization supplied by the synthetic host.
   */
  private bool $allowed = TRUE;

  /**
   * Injects a required evidence outage.
   */
  private bool $evidenceFails = FALSE;

  /**
   * Reads the saved entity before commit to exercise cache recovery.
   */
  private bool $observe = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $this->container->get('database')->schema()->createTable('record_edit_evidence', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
      ],
    ]);
  }

  /**
   * An edit preserves identity and history, then refuses the old revision.
   */
  public function testRecordEditPreservesHistoryAndRejectsStale(): void {
    $source = $this->source();
    $revision = (int) $source->getRevisionId();
    $result = $this->writer()->update('entity_test_rev', (int) $source->id(), $revision, ['name' => 'Updated']);
    $this->assertSame($source->uuid(), $result->uuid());
    $this->assertSame($source->id(), $result->id());
    $this->assertNotSame($revision, (int) $result->getRevisionId());
    $this->assertSame('Original', $this->storage()->loadRevision($revision)->label());
    $this->assertSame('Updated', $this->storage()->loadUnchanged($source->id())->label());
    $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), $revision, ['name' => 'Stale']), \LogicException::class);
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * Fresh authorization is required for operator and machine writes.
   */
  public function testRecordEditRechecksBothActorModes(): void {
    $source = $this->source();
    $this->allowed = FALSE;
    foreach ([FALSE, TRUE] as $agent) {
      $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Denied'], $agent), AccessDeniedHttpException::class);
    }
    $this->assertSame('Original', $this->storage()->loadUnchanged($source->id())->label());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * A locked read must not authorize a stale persistent entity snapshot.
   */
  public function testRecordEditRefreshesLockedSnapshot(): void {
    $source = $this->source();
    $this->storage()->loadUnchanged($source->id());
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['name' => 'Restricted'])->condition('id', $source->id())->execute();
    }
    $writer = $this->writer(static fn(ContentEntityInterface $record): bool => $record->label() !== 'Restricted');
    $this->refused(fn() => $writer->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Forbidden overwrite']), AccessDeniedHttpException::class);
    $this->assertSame('Restricted', $this->storage()->loadUnchanged($source->id())->label());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * A caller snapshot cannot overwrite a revision committed before its lock.
   */
  public function testRecordEditRejectsConcurrentSnapshot(): void {
    $source = $this->source();
    $db = $this->container->get('database');
    if ($db->driver() === 'mysql') {
      $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    Database::addConnectionInfo('record_snapshot_writer', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'record_snapshot_writer');
    $root = $db->startTransaction();
    try {
      $db->select('entity_test_rev', 'r')->fields('r')->execute()->fetchAll();
      $revision = $other->select('entity_test_rev_revision', 'r')->fields('r')
        ->condition('revision_id', $source->getRevisionId())->execute()->fetchAssoc();
      $revision['revision_id'] = (int) $source->getRevisionId() + 1;
      $revision['name'] = 'Concurrent revision';
      $other->insert('entity_test_rev_revision')->fields($revision)->execute();
      $other->update('entity_test_rev')->fields([
        'revision_id' => $revision['revision_id'],
        'name' => $revision['name'],
      ])->condition('id', $source->id())->execute();
      $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Stale overwrite']), \LogicException::class);
      $this->assertSame(0, $this->evidenceCount());
    }
    finally {
      $root->rollBack();
      unset($root);
      Database::closeConnection('default', 'record_snapshot_writer');
      Database::removeConnection('record_snapshot_writer');
    }
    $this->assertSame('Concurrent revision', $this->storage()->loadUnchanged($source->id())->label());
  }

  /**
   * A mixed update containing a protected field cannot partially apply.
   */
  public function testRecordEditRefusesProtectedFields(): void {
    $source = $this->source();
    $values = ['name' => 'Partial', 'uuid' => 'changed'];
    $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), $values), \InvalidArgumentException::class);
    $this->assertSame('Original', $this->storage()->load($source->id())->label());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * Missing records and unmapped types never reach the persistence adapter.
   */
  public function testRecordEditRefusesMissingAndUnmapped(): void {
    $this->refused(fn() => $this->writer()->update('entity_test_rev', 9999, 1, ['name' => 'Missing']), \InvalidArgumentException::class);
    $this->refused(fn() => $this->writer()->update('user', 1, 1, ['name' => 'Unmapped']), \InvalidArgumentException::class);
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * A required evidence outage rolls back the real revision and cached read.
   */
  public function testRecordEditEvidenceFailureRollsBack(): void {
    $source = $this->source();
    $this->evidenceFails = TRUE;
    $this->observe = TRUE;
    $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Uncommitted']), \RuntimeException::class);
    $this->assertSame('Original', $this->storage()->load($source->id())->label());
    $this->assertSame((int) $source->getRevisionId(), (int) $this->storage()->loadUnchanged($source->id())->getRevisionId());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * A failed root COMMIT must recover the connection and cached entity.
   */
  public function testRecordEditDeferredCommitFailureRecovers(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred constraints require PostgreSQL.');
    }
    $source = $this->source();
    $db->query('CREATE TABLE {record_edit_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {record_edit_evidence} ADD CONSTRAINT record_edit_deferred FOREIGN KEY (id) REFERENCES {record_edit_parent}(id) DEFERRABLE INITIALLY DEFERRED');
    $this->observe = TRUE;
    $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Uncommitted']), \Exception::class);
    $this->assertSame('Original', $this->storage()->load($source->id())->label());
    $this->assertSame(0, $this->evidenceCount());
    $db->query('ALTER TABLE {record_edit_evidence} DROP CONSTRAINT record_edit_deferred');
    $this->assertSame('Recovered', $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Recovered'])->label());
  }

  /**
   * An independent writer excludes an edit before its persistence callback.
   */
  public function testRecordEditIndependentWriterExclusion(): void {
    $source = $this->source();
    $db = $this->container->get('database');
    Database::addConnectionInfo('record_edit_locker', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'record_edit_locker');
    $transaction = $other->startTransaction();
    $query = $other->select('entity_test_rev', 'r')->fields('r', ['id'])->condition('id', $source->id());
    $query->forUpdate();
    $query->execute()->fetchField();
    $pgsql = $db->driver() === 'pgsql';
    $db->query($pgsql ? "SET lock_timeout = '100ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    try {
      $this->refused(fn() => $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Contended']), \Exception::class);
      $this->assertSame(0, $this->evidenceCount());
    }
    finally {
      $transaction->rollBack();
      $db->query($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
      Database::closeConnection('default', 'record_edit_locker');
      Database::removeConnection('record_edit_locker');
    }
    $this->assertSame('After lock', $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'After lock'])->label());
  }

  /**
   * A nested edit joins the caller transaction and cannot survive its rollback.
   */
  public function testRecordEditJoinsCallerRollback(): void {
    $source = $this->source();
    $transaction = $this->container->get('database')->startTransaction();
    $this->observe = TRUE;
    $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Nested']);
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame('Original', $this->storage()->load($source->id())->label());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * A committed root cannot retain observations from a rolled-back savepoint.
   */
  public function testRecordEditCallerSavepointRollbackClearsCache(): void {
    $source = $this->source();
    $db = $this->container->get('database');
    $root = $db->startTransaction();
    $savepoint = $db->startTransaction('caller_savepoint');
    $this->observe = TRUE;
    $this->writer()->update('entity_test_rev', (int) $source->id(), (int) $source->getRevisionId(), ['name' => 'Nested']);
    $this->assertSame('Nested', $this->storage()->load($source->id())->label());
    $savepoint->rollBack();
    unset($savepoint);
    TransactionScope::commit($root);
    $this->assertSame('Original', $this->storage()->load($source->id())->label());
    $this->assertSame((int) $source->getRevisionId(), (int) $this->storage()->load($source->id())->getRevisionId());
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * Creates the original revision.
   */
  private function source(): EntityTestRev {
    $entity = EntityTestRev::create(['name' => 'Original']);
    $entity->save();
    return $entity;
  }

  /**
   * Returns the installed revisioned entity storage.
   */
  private function storage(): RevisionableStorageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    if (!$storage instanceof RevisionableStorageInterface) {
      throw new \LogicException('The fixture requires revisioned storage.');
    }
    return $storage;
  }

  /**
   * Counts committed local evidence.
   */
  private function evidenceCount(): int {
    return (int) $this->container->get('database')->select('record_edit_evidence')->countQuery()->execute()->fetchField();
  }

  /**
   * Requires the operation to fail with the expected error family.
   */
  private function refused(callable $operation, string $class): void {
    try {
      $operation();
    }
    catch (\Throwable $error) {
      $this->assertInstanceOf($class, $error);
      return;
    }
    $this->fail('The edit must refuse.');
  }

  /**
   * Supplies the mapped storage and guarded save/evidence adapter.
   */
  private function writer(?\Closure $authorize = NULL): RecordEdits {
    $db = $this->container->get('database');
    return new RecordEdits($db, $this->container->get('entity_type.manager'), ['entity_test_rev' => ['name']],
      $authorize ?? fn(ContentEntityInterface $record, bool $agent): bool => $this->allowed,
      function (ContentEntityInterface $record, string $operation, string $reason) use ($db): void {
        $record->setNewRevision(TRUE);
        $record->save();
        if ($this->observe) {
          $this->storage()->load($record->id());
        }
        if ($this->evidenceFails) {
          throw new \RuntimeException('Required synthetic evidence unavailable.');
        }
        $db->insert('record_edit_evidence')->fields(['id' => $record->id(), 'operation' => $operation])->execute();
      });
  }

}
