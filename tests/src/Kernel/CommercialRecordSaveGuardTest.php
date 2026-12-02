<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\RecordSaveGuard;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\entity_test\Entity\EntityTestMulRev;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises non-form writes through real entity-storage presave hooks.
 *
 * Failure cases: current/proposed access, stale revisions, immutable identity,
 * protected fields, forged attribution, tombstones, direct activity creation,
 * corrections, parent access, required evidence and competing writers.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialRecordSaveGuardTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_record_guard_test',
  ];

  /**
   * Trusted adapter state, unavailable to entity input.
   */
  private \stdClass $context;

  /**
   * Current access and evidence outage injections.
   */
  private bool $allowed = TRUE;

  /**
   * Current activity parent access.
   */
  private bool $parentAllowed = TRUE;

  /**
   * Required evidence outage.
   */
  private bool $evidenceFails = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test', 'entity_test_rev', 'entity_test_mulrev'] as $type) {
      $this->installEntitySchema($type);
    }
    $actor = User::create(['name' => 'Synthetic operator', 'status' => 1]);
    $actor->save();
    $db = $this->container->get('database');
    $db->schema()->createTable('guard_evidence', [
      'fields' => [
        'record_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
    ]);
    $this->context = (object) [
      'operation' => 'edit',
      'draftActor' => NULL,
      'actorId' => (int) $actor->id(),
    ];
    $this->context->guard = new RecordSaveGuard($db, $this->container->get('entity_type.manager'), [
      'entity_test' => 'contact',
      'entity_test_rev' => 'opportunity',
      'entity_test_mulrev' => 'activity',
    ], fn(ContentEntityInterface $record): bool => $this->allowed && $record->label() !== 'Restricted',
      static function (): void {},
      fn(): bool => $this->parentAllowed,
      static fn(ContentEntityInterface $record): string => (string) $record->get('revision_reason')->value,
      function (ContentEntityInterface $record, string $operation) use ($db): void {
        $db->insert('guard_evidence')->fields(['record_uuid' => $record->uuid(), 'operation' => $operation])->execute();
        if ($this->evidenceFails) {
          throw new \RuntimeException('Required evidence unavailable.');
        }
      },
    );
    $this->container->set('agency.record_guard_test_context', $this->context);
  }

  /**
   * Direct writes cannot skip current access or use proposed values as access.
   */
  public function testRecordSaveGuardCurrentAccess(): void {
    $record = $this->opportunity();
    $this->allowed = FALSE;
    $this->refused($record->set('name', 'Attempted'), 'not permitted');
    $this->allowed = TRUE;
    $db = $this->container->get('database');
    $db->update('entity_test_rev')->fields(['name' => 'Restricted'])->condition('id', $record->id())->execute();
    $db->update('entity_test_rev_revision')->fields(['name' => 'Restricted'])->condition('id', $record->id())->execute();
    $this->refused($record->set('name', 'Spoofed accessible'), 'not permitted');
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * Direct storage writes preserve revision history and reject stale copies.
   */
  public function testRecordSaveGuardStaleRevision(): void {
    $record = $this->opportunity();
    $stale = clone $record;
    $revision = $record->getRevisionId();
    $record->set('name', 'Current')->save();
    $this->refused($stale->set('name', 'Stale overwrite'), 'Reload before saving');
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    if (!$storage instanceof RevisionableStorageInterface) {
      throw new \LogicException('Synthetic storage must retain revisions.');
    }
    $this->assertSame('Current', $storage->loadUnchanged($record->id())->label());
    $this->assertSame('Synthetic opportunity', $storage->loadRevision($revision)->label());
  }

  /**
   * A caller snapshot cannot overwrite a revision committed before its lock.
   */
  public function testRecordSaveGuardRejectsConcurrentSnapshot(): void {
    $source = $this->opportunity();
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
      $this->refused($source->set('name', 'Stale overwrite'), 'Reload before saving');
      $this->assertSame(1, $this->evidenceCount());
    }
    finally {
      $root->rollBack();
      unset($root);
      Database::closeConnection('default', 'record_snapshot_writer');
      Database::removeConnection('record_snapshot_writer');
    }
    $this->assertSame('Concurrent revision', $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->loadUnchanged($source->id())->label());
  }

  /**
   * A changed creation time or UUID cannot be written by a generic save.
   */
  public function testRecordSaveGuardImmutableIdentity(): void {
    $record = $this->opportunity();
    $this->refused((clone $record)->set('created', 1), 'creation time cannot be changed');
    $this->refused((clone $record)->set('uuid', '00000000-0000-4000-8000-000000000001'), 'creation time cannot be changed');
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * Ordinary writes cannot change stage or attach commercial identity.
   */
  public function testRecordSaveGuardProtectedFields(): void {
    $record = $this->opportunity();
    $this->refused((clone $record)->set('stage', 'won'), 'controlled action');
    $this->refused((clone $record)->set('won_client', 1), 'controlled action');
    foreach (['transition', 'agent_transition'] as $operation) {
      $this->context->operation = $operation;
      foreach (['won_client', 'sow_document', 'sow_revision'] as $field) {
        $this->refused((clone $record)->set($field, 1), 'controlled action');
      }
    }
    $this->context->operation = 'transition';
    $record->setNewRevision(TRUE);
    $record->set('stage', 'qualified')->save();
    $this->assertSame('qualified', $this->fresh($record)->get('stage')->value);
    $this->context->operation = 'edit';
    $contact = EntityTest::create(['name' => 'Synthetic contact', 'email' => 'Person@Example.invalid']);
    $contact->save();
    foreach (['transition', 'agent_transition', 'convert'] as $operation) {
      $this->context->operation = $operation;
      $this->refused((clone $contact)->set('merged_into', 999), 'controlled action');
      if ($operation !== 'convert') {
        $this->refused((clone $contact)->set('client_user', 1), 'controlled action');
      }
    }
    $contact->set('client_user', 1)->save();
    $this->assertSame(1, (int) $this->fresh($contact)->get('client_user')->target_id);
  }

  /**
   * Receipt-only attribution refuses caller input but permits a trusted draft.
   */
  public function testRecordSaveGuardAttribution(): void {
    $record = $this->opportunity();
    $this->refused((clone $record)->set('first_touch', 'forged'), 'Attribution is server-owned');
    $this->context->draftActor = $this->context->actorId;
    $draft = EntityTestRev::create(['name' => 'Synthetic draft', 'stage' => 'inbound', 'first_touch' => 'verified']);
    $draft->save();
    $this->context->draftActor = NULL;
    $this->refused($draft->set('first_touch', 'rewritten'), 'Attribution is server-owned');
    $this->assertSame('verified', $this->fresh($draft)->get('first_touch')->value);
  }

  /**
   * Contact normalization persists once and merged tombstones cannot be edited.
   */
  public function testRecordSaveGuardContactTombstone(): void {
    $contact = EntityTest::create(['name' => 'Synthetic contact', 'email' => 'Person@Example.invalid']);
    $contact->save();
    $this->assertSame('person@example.invalid', $contact->get('email')->value);
    $this->assertSame('Person@Example.invalid', $contact->get('email_original')->value);
    $this->context->operation = 'merge';
    $contact->set('merged_into', 999)->set('merge_token', 'synthetic')->save();
    $this->context->operation = 'edit';
    $this->refused($contact->set('name', 'Resurrected'), 'tombstones');
    $source = $this->opportunity();
    $this->refused($source->set('contact', $contact->id()), 'active contact');
  }

  /**
   * Activity creation and correction require controlled context and a reason.
   */
  public function testRecordSaveGuardActivityCorrections(): void {
    $activity = EntityTestMulRev::create(['name' => 'Synthetic activity', 'client_user' => 1]);
    $this->refused($activity, 'activity service');
    $this->context->operation = 'activity';
    $activity->save();
    $this->assertSame(1, (int) $activity->get('created_by')->target_id);
    $this->context->operation = 'edit';
    $this->refused((clone $activity)->set('name', 'Corrected'), 'revision reason');
    $activity->set('revision_reason', 'Corrected typo');
    $this->context->operation = 'agent_edit';
    $this->refused(clone $activity, 'revision reason');
    $this->context->operation = 'edit';
    $activity->setNewRevision(TRUE);
    $activity->set('name', 'Corrected')->save();
    $this->assertSame('Corrected', $this->fresh($activity)->label());
  }

  /**
   * A parent access denial rolls back the entire entity save.
   */
  public function testRecordSaveGuardParentDenial(): void {
    $this->context->operation = 'activity';
    $this->parentAllowed = FALSE;
    $activity = EntityTestMulRev::create(['name' => 'Synthetic activity', 'client_user' => 1]);
    $this->refused($activity, 'parent is not accessible');
    $this->assertSame(0, $this->evidenceCount());
  }

  /**
   * Required evidence failure leaves neither entity revision nor evidence row.
   */
  public function testRecordSaveGuardEvidenceRollback(): void {
    $record = $this->opportunity();
    $revision = $record->getRevisionId();
    $this->evidenceFails = TRUE;
    $record->setNewRevision(TRUE);
    $this->refused($record->set('name', 'Uncommitted'), 'Required evidence unavailable');
    $current = $this->fresh($record);
    $this->assertSame('Synthetic opportunity', $current->label());
    $this->assertSame($revision, $current->getRevisionId());
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * A competing transaction excludes a direct storage writer.
   */
  public function testRecordSaveGuardIndependentWriter(): void {
    $record = $this->opportunity();
    $db = $this->container->get('database');
    Database::addConnectionInfo('guard_locker', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'guard_locker');
    $transaction = $other->startTransaction();
    $query = $other->select('entity_test_rev', 'r')->fields('r', ['id'])->condition('id', $record->id());
    $query->forUpdate();
    $query->execute()->fetchField();
    $pgsql = $db->driver() === 'pgsql';
    $db->query($pgsql ? "SET lock_timeout = '100ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    try {
      $this->refused($record->set('name', 'Contending'), '');
    }
    finally {
      $transaction->rollBack();
      $db->query($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
      Database::closeConnection('default', 'guard_locker');
      Database::removeConnection('guard_locker');
    }
    $this->assertSame('Synthetic opportunity', $this->fresh($record)->label());
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * Creates a valid initial opportunity through guarded storage.
   */
  private function opportunity(): EntityTestRev {
    $record = EntityTestRev::create(['name' => 'Synthetic opportunity', 'stage' => 'inbound']);
    $record->save();
    return $record;
  }

  /**
   * Loads committed storage, not a caller's mutated entity object.
   */
  private function fresh(ContentEntityInterface $record): ContentEntityInterface {
    $value = $this->container->get('entity_type.manager')->getStorage($record->getEntityTypeId())->loadUnchanged($record->id());
    if (!$value instanceof ContentEntityInterface) {
      throw new \LogicException('Synthetic record is unavailable.');
    }
    return $value;
  }

  /**
   * Counts committed evidence rows.
   */
  private function evidenceCount(): int {
    return (int) $this->container->get('database')->select('guard_evidence')->countQuery()->execute()->fetchField();
  }

  /**
   * Requires an actual entity-storage refusal, never just a helper return.
   */
  private function refused(ContentEntityInterface $record, string $message): void {
    try {
      $record->save();
      $this->fail('A forbidden direct storage write was accepted.');
    }
    catch (EntityStorageException $error) {
      $this->assertStringContainsString(strtolower($message), strtolower($error->getMessage()));
    }
  }

}
