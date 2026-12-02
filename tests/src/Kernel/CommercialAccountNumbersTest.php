<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\AccountNumbers;
use Drupal\agency_commercial\SharedCommercialSequence;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Transaction;
use Drupal\agency_migrate\Exception\MigrateRefusal;
use Drupal\Tests\agency\Traits\CommercialSequenceFixtureTrait;
use Drupal\agency_commercial\CommercialCustodySchema;
use Drupal\agency_commercial\PipelineMigration\CommercialCustodyCopy;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies account assignment on real revisioned records and SQL receipts.
 *
 * Failure modes: denied issuer, request reuse across identities, direct/stale
 * assignment, owner change, missing evidence, retirement reuse and collisions.
 * Terminal conversion proof must detect removed receipts without repairing them
 * and preserve original issuance across a different authorized verifier.
 * Revoked storage authority must also refuse existing-account retries,
 * registration and retirement, which need no new sequence allocation.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialAccountNumbersTest extends KernelTestBase {

  use UserCreationTrait;
  use CommercialSequenceFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_account_test',
  ];

  /**
   * Writer bound to the synthetic storage and current adapters.
   */
  private AccountNumbers $writer;

  /**
   * Current issuer permission.
   */
  private bool $allowed = TRUE;

  /**
   * Whether required evidence can be recorded.
   */
  private bool $evidenceAvailable = TRUE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $this->installConfig(['system', 'user']);
    $this->setCurrentUser($this->createUser([], 'issuer', TRUE));
    $db = $this->container->get('database');
    $db->schema()->createTable('account_registry', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'canonical_number' => ['type' => 'varchar', 'length' => 255],
        'profile_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'idempotency_key' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'issued_at' => ['type' => 'int', 'not null' => TRUE],
        'issued_by' => ['type' => 'int', 'not null' => TRUE],
        'retired_at' => ['type' => 'int'],
      ],
      'primary key' => ['id'],
      'unique keys' => [
        'number' => ['canonical_number'],
        'subject' => ['profile_uuid'],
        'request' => ['idempotency_key'],
      ],
    ]);
    $db->schema()->createTable('account_requests', [
      'fields' => [
        'request_key' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'subject_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
      ],
      'primary key' => ['request_key'],
    ]);
    $db->schema()->createTable('account_evidence', [
      'fields' => ['subject_id' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $this->configureWriter();
  }

  /**
   * Rebuilds the same business adapters with optional shared allocation.
   */
  private function configureWriter(?SharedCommercialSequence $sequence = NULL, ?\Closure $authority = NULL): void {
    $db = $this->container->get('database');
    $this->writer = new AccountNumbers(
      $db, $this->container->get('entity_type.manager'),
      $this->container->get('current_user'), $this->container->get('datetime.time'),
      'entity_test_rev', 'entity_test_rev', 'account_number', 'account_registry', 'account_requests',
      fn() => $this->allowed,
      static fn(ContentEntityInterface $record): bool => (int) $record->get('user_id')->target_id > 0,
      static fn(): string => 'ACCT-',
      function (ContentEntityInterface $record) use ($db): void {
        if (!$this->evidenceAvailable) {
          throw new \RuntimeException('Required evidence unavailable.');
        }
        $db->insert('account_evidence')->fields(['subject_id' => $record->id()])->execute();
      },
      static fn(ContentEntityInterface $record): string => (string) $record->get('user_id')->target_id,
      $sequence,
      $authority,
    );
    $this->container->set('agency_account_test.writer', $this->writer);
  }

  /**
   * Every account mutation retains operation authority inside its transaction.
   */
  public function testAccountAuthorityAfterIssuance(): void {
    $authority = new \ArrayObject(['allowed' => TRUE]);
    $db = $this->container->get('database');
    $this->configureWriter(NULL, static function () use ($db, $authority): void {
      if (!$db->inTransaction()) {
        throw new \LogicException('Missing authority transaction.');
      }
      if (!$authority['allowed']) {
        throw new \LogicException('Storage authority revoked.');
      }
    });
    $record = $this->record();
    $number = $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    $authority['allowed'] = FALSE;
    foreach ([
      fn() => $this->writer->issue((int) $record->id(), 'synthetic-request-0002'),
      fn() => $this->writer->retire($record),
      fn() => $this->writer->registerExisting(),
    ] as $operation) {
      try {
        $operation();
        $this->fail('Revoked custody must refuse without changing receipts.');
      }
      catch (\LogicException | \RuntimeException $error) {
        $this->assertSame('Storage authority revoked.', ($error->getPrevious() ?? $error)->getMessage());
      }
    }
    $this->assertSame(1, $this->rows('account_requests'));
    $this->assertNull($db->select('account_registry', 'r')->fields('r', ['retired_at'])->execute()->fetchField());
    $this->assertSame($number, $this->reload($record)->get('account_number')->value);
  }

  /**
   * An assignment and its required evidence commit once across retries.
   */
  public function testAccountIssueAndRetry(): void {
    $record = $this->record();
    $number = $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    $this->assertMatchesRegularExpression('/^ACCT-[0-9]{8}$/', $number);
    $this->assertSame($number, $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
    $this->assertSame(1, $this->rows('account_registry'));
    $this->assertSame(1, $this->rows('account_evidence'));
    $this->assertSame($number, $this->reload($record)->get('account_number')->value);
    $db = $this->container->get('database');
    $current = $this->container->get('current_user');
    $originalActor = $current->getAccount();
    $other = $this->createUser([], 'account-verifier', TRUE);
    $current->setAccount($other);
    $proofTransaction = $db->startTransaction();
    try {
      $proof = $this->writer->verification((int) $record->id(), $number);
      $proof();
      $this->assertSame(1, $this->rows('account_requests'));
      $db->delete('account_requests')->execute();
      try {
        $proof();
        $this->fail('A deleted issuance receipt must invalidate conversion.');
      }
      catch (\LogicException $error) {
        $this->assertSame('conversion_provider_predicates_changed', $error->getMessage());
      }
      try {
        $this->writer->verification((int) $record->id());
        $this->fail('Obtaining a proof must not repair a deleted receipt.');
      }
      catch (\LogicException $error) {
        $this->assertSame('Account issuance proof is unavailable.', $error->getMessage());
      }
      $this->assertSame(0, $this->rows('account_requests'));
    }
    finally {
      $proofTransaction->rollBack();
      unset($proofTransaction);
      $current->setAccount($originalActor);
    }
    $this->assertSame(1, $this->rows('account_requests'));
    $this->enableModules(['key', 'encrypt', 'audit_chain', 'agency_migrate']);
    $this->container->get('module_handler')->loadInclude('agency_commercial', 'install');
    $this->installSchema('agency_commercial', array_keys(agency_commercial_schema()));
    $db = $this->container->get('database');
    $population = array_fill_keys(array_keys(CommercialCustodySchema::tables()), []);
    $population['agency_account_number_registry'] = array_map(static fn(object $row): array => (array) $row,
      $db->select('account_registry', 'r')->fields('r')->execute()->fetchAll());
    $population['agency_account_number_request'] = array_map(static fn(object $row): array => (array) $row,
      $db->select('account_requests', 'r')->fields('r')->execute()->fetchAll());
    $fault = new class() {

      /**
       * Simulates a required custody-evidence outage after all inserts.
       */
      public bool $fail = TRUE;

    };
    $copy = new CommercialCustodyCopy($db,
      function (array $actual) use ($population): void {
        $this->assertSame($population, $actual);
      },
      static function () use ($fault): void {
        if ($fault->fail) {
          throw new CommercialRefusal('synthetic_custody_evidence_failure');
        }
      },
    );
    $root = $db->startTransaction();
    try {
      try {
        $copy->restore($population);
        $this->fail('Missing custody evidence must roll back every native table.');
      }
      catch (CommercialRefusal $error) {
        $this->assertSame('synthetic_custody_evidence_failure', $error->getMessage());
      }
      $this->assertSame(0, $this->rows('agency_account_number_registry'));
      $this->assertSame(0, $this->rows('agency_account_number_request'));
      $fault->fail = FALSE;
      $copy->restore($population);
      $copy->restore($population);
      $copy->reconcile($population, static function (): void {});
      $this->assertEquals($population['agency_account_number_registry'], array_map(static fn(object $row): array => (array) $row,
        $db->select('agency_account_number_registry', 'r')->fields('r')->execute()->fetchAll()));
      $db->update('agency_account_number_registry')->fields(['canonical_number' => 'CHANGED'])->execute();
      try {
        $copy->restore($population);
        $this->fail('Changed reserved numbers cannot be overwritten by retry.');
      }
      catch (CommercialRefusal $error) {
        $this->assertSame('commercial_custody_conflict', $error->getMessage());
      }
    }
    finally {
      $root->rollBack();
    }
    $this->assertSame(0, $this->rows('agency_account_number_registry'));
    $this->assertSame($number, $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
    $boundary = new class() {
      /**
       * Whether the injected callback replaces the root.
       */
      public bool $replace = FALSE;

      /**
       * Original root held by the caller.
       */
      public ?Transaction $root = NULL;

      /**
       * Replacement root owned by the fault fixture for cleanup.
       */
      public ?Transaction $replacement = NULL;

    };
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnCallback(function () use ($boundary, $db): string {
      if ($boundary->replace && $boundary->root !== NULL) {
        $boundary->root->rollBack();
        $boundary->root = NULL;
        $boundary->replacement = $db->startTransaction();
      }
      return $this->container->get('uuid')->generate();
    });
    $sequence = $this->sharedSequence('account_registry', $uuid);
    $this->configureWriter($sequence);
    try {
      $sequence->insert($db, 'sequence_peer', []);
      $this->fail('An allocation cannot escape the caller root transaction.');
    }
    catch (MigrateRefusal $error) {
      $this->assertSame('writer_transaction_required', $error->getMessage());
    }
    $this->assertSame($number, $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
    $this->assertSame(0, $this->sequenceReservations());
    $other = $this->record();
    $this->assertSame('ACCT-00002001', $this->writer->issue((int) $other->id(), 'synthetic-shared-0001'));
    $this->assertSame(1, $this->sequenceReservations());
    $third = $this->record();
    $this->evidenceAvailable = FALSE;
    try {
      $this->writer->issue((int) $third->id(), 'synthetic-shared-0002');
      $this->fail('Evidence failure must roll back the shared reservation.');
    }
    catch (\RuntimeException) {
      $this->assertSame(1, $this->sequenceReservations());
      $this->assertTrue($this->reload($third)->get('account_number')->isEmpty());
    }
    $this->evidenceAvailable = TRUE;
    $this->assertSame('ACCT-00002003', $this->writer->issue((int) $third->id(), 'synthetic-shared-0002'));
    $legacy = $this->record();
    $this->seedLegacy($legacy, 'HISTORIC-ACCOUNT');
    $this->writer->registerExisting();
    $this->assertSame(3, $this->sequenceReservations());
    $this->assertSame(2004, (int) $db->select('account_registry', 'r')->fields('r', ['id'])
      ->condition('profile_uuid', $legacy->uuid())->execute()->fetchField());
    $root = $db->startTransaction();
    try {
      try {
        $sequence->insert($db, 'sequence_peer', []);
        $this->fail('Native allocation must refuse source authority.');
      }
      catch (MigrateRefusal $error) {
        $this->assertSame('allocation_authority_changed', $error->getMessage());
      }
      $db->update('agency_migrate_authority_state')->fields(['state' => 'agency', 'version' => 2])->condition('domain', 'crm')->execute();
      $peer = $sequence->insert($db, 'sequence_peer', []);
      $this->assertSame(2005, $peer);
    }
    finally {
      $root->rollBack();
      unset($root);
    }
    $this->assertSame(3, $this->sequenceReservations());
    $this->assertSame(1, $this->rows('sequence_peer'));
    $nested = $this->record();
    $outer = $db->startTransaction();
    $child = $db->startTransaction('commercial_business_scope');
    $this->assertSame('ACCT-00002006', $this->writer->issue((int) $nested->id(), 'synthetic-nested-0001'));
    $child->rollBack();
    unset($child);
    IntakeTransaction::commit($outer);
    $this->assertSame(3, $this->sequenceReservations());
    $this->assertTrue($this->reload($nested)->get('account_number')->isEmpty());
    $boundary->root = $db->startTransaction();
    $boundary->replace = TRUE;
    try {
      $sequence->insert($db, 'account_registry', []);
      $this->fail('A replaced root must be refused before inserting a business row.');
    }
    catch (MigrateRefusal $error) {
      $this->assertSame('commercial_sequence_transaction_changed', $error->getMessage());
    }
    finally {
      $boundary->replacement?->rollBack();
      $boundary->replacement = NULL;
    }
    $this->assertSame(3, $this->sequenceReservations());
    $this->assertSame(1, $this->rows('sequence_peer'));

  }

  /**
   * Current authorization is rechecked on an otherwise exact retry.
   */
  public function testAccountRevokedIssuerCannotReplay(): void {
    $record = $this->record();
    $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    $this->allowed = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
  }

  /**
   * A request cannot assign a second subject's number.
   */
  public function testAccountRequestCannotChangeSubject(): void {
    $first = $this->record();
    $other = $this->record();
    $this->writer->issue((int) $first->id(), 'synthetic-request-0001');
    try {
      $this->writer->issue((int) $other->id(), 'synthetic-request-0001');
      $this->fail('A request cannot change its subject.');
    }
    catch (\RuntimeException) {
      $this->assertSame(1, $this->rows('account_registry'));
      $this->assertTrue($this->reload($other)->get('account_number')->isEmpty());
    }
  }

  /**
   * Every successful key binds the subject, including an already issued one.
   */
  public function testAccountSecondSuccessfulKeyCannotChangeSubject(): void {
    $first = $this->record();
    $other = $this->record();
    $number = $this->writer->issue((int) $first->id(), 'synthetic-request-0001');
    $this->assertSame($number, $this->writer->issue((int) $first->id(), 'synthetic-request-0002'));
    try {
      $this->writer->issue((int) $other->id(), 'synthetic-request-0002');
      $this->fail('A successful second key must remain bound to its subject.');
    }
    catch (\RuntimeException) {
      $this->assertSame(1, $this->rows('account_registry'));
      $this->assertTrue($this->reload($other)->get('account_number')->isEmpty());
    }
  }

  /**
   * Issuance creates a revision and does not rewrite the pre-issuance value.
   */
  public function testAccountIssuancePreservesPriorRevision(): void {
    $record = $this->record();
    $revision = $record->getRevisionId();
    $number = $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    $current = $this->reload($record);
    $this->assertNotSame($revision, $current->getRevisionId());
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $prior = $storage->loadRevision($revision);
    $this->assertInstanceOf(ContentEntityInterface::class, $prior);
    $this->assertTrue($prior->get('account_number')->isEmpty());
    $this->assertSame($number, $current->get('account_number')->value);
  }

  /**
   * A presave check holds the issuance lock through the enclosing save.
   */
  public function testAccountOrdinarySaveExcludesConcurrentIssuance(): void {
    $record = $this->record();
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    $this->writer->assertSave($record);
    $options = $db->getConnectionOptions();
    $class = $db::class;
    $competing = new $class($class::open($options), $options);
    $competing->query($db->driver() === 'pgsql' ? "SET lock_timeout = '100ms'" : 'SET innodb_lock_wait_timeout = 1');
    try {
      $competing->query('SELECT id FROM {entity_test_rev} WHERE id = :id FOR UPDATE', [':id' => $record->id()]);
      $this->fail('Issuance must wait until the ordinary save commits.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame(0, $this->rows('account_registry'));
    }
    finally {
      $transaction->rollBack();
    }
    $this->assertSame((string) $record->id(), (string) $competing->query('SELECT id FROM {entity_test_rev} WHERE id = :id FOR UPDATE', [':id' => $record->id()])->fetchField());
  }

  /**
   * Failed evidence cannot leave an assignment or reservation behind.
   */
  public function testAccountEvidenceFailureRollsBackAndRetries(): void {
    $record = $this->record();
    $this->evidenceAvailable = FALSE;
    try {
      $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
      $this->fail('Evidence must be required before issuance returns.');
    }
    catch (\RuntimeException) {
      $this->assertSame(0, $this->rows('account_registry'));
      $this->assertSame(0, $this->rows('account_evidence'));
      $this->assertSame(0, $this->rows('account_requests'));
      $this->assertTrue($this->reload($record)->get('account_number')->isEmpty());
    }
    $this->evidenceAvailable = TRUE;
    $this->assertNotSame('', $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
    $this->assertSame(1, $this->rows('account_registry'));
  }

  /**
   * Presave enforcement rejects direct assignments, stale saves and new owners.
   */
  public function testAccountAssignmentAndIdentityStayImmutable(): void {
    $record = $this->record();
    $record->set('account_number', 'FORGED-1');
    try {
      $record->save();
      $this->fail('A direct assignment must refuse.');
    }
    catch (EntityStorageException) {
      $this->assertSame(0, $this->rows('account_registry'));
    }
    $stale = $this->reload($record);
    $number = $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    foreach ([$stale, $this->reload($record)->set('user_id', 999)] as $changed) {
      try {
        $changed->save();
        $this->fail('A stale value or changed owner must refuse.');
      }
      catch (EntityStorageException) {
        $this->assertSame($number, $this->reload($record)->get('account_number')->value);
      }
    }
  }

  /**
   * Deletion retains the assigned number as a tombstone.
   */
  public function testAccountDeletionDoesNotRecycleNumber(): void {
    $record = $this->record();
    $number = $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    $this->reload($record)->delete();
    $other = $this->record();
    $this->assertNotSame($number, $this->writer->issue((int) $other->id(), 'synthetic-request-0002'));
    $this->assertSame(2, $this->rows('account_registry'));
    $retired = $this->container->get('database')->select('account_registry', 'r')->fields('r', ['retired_at'])->condition('canonical_number', $number)->execute()->fetchField();
    $this->assertGreaterThan(0, (int) $retired);
  }

  /**
   * Preserved legacy values reserve their canonical key without rewriting it.
   */
  public function testAccountLegacyRegistrationAndSequenceCollision(): void {
    $record = $this->record();
    $this->seedLegacy($record, ' acct-00000002 ');
    $this->writer->registerExisting();
    $this->writer->registerExisting();
    $this->assertSame(' acct-00000002 ', $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
    $other = $this->record();
    try {
      $this->writer->issue((int) $other->id(), 'synthetic-request-0001');
      $this->fail('A completed request for a legacy account must stay bound.');
    }
    catch (\RuntimeException) {
      $this->assertTrue($this->reload($other)->get('account_number')->isEmpty());
    }
    $this->assertSame('ACCT-00000003', $this->writer->issue((int) $other->id(), 'synthetic-request-0002'));
    $this->assertSame(2, $this->rows('account_registry'));
  }

  /**
   * Canonical legacy collisions roll back the entire registration batch.
   */
  public function testAccountLegacyCollisionRollsBackRegistration(): void {
    $this->seedLegacy($this->record(), ' Legacy-42 ');
    $this->seedLegacy($this->record(), 'LEGACY-42');
    try {
      $this->writer->registerExisting();
      $this->fail('Canonical duplicate values must refuse.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Legacy account numbers conflict; reconcile before installation.', $error->getMessage());
      $this->assertSame(0, $this->rows('account_registry'));
    }
  }

  /**
   * Another transaction excludes issuance until its record lock is released.
   */
  public function testAccountIndependentWriterAndRetry(): void {
    $record = $this->record();
    $db = $this->container->get('database');
    $options = $db->getConnectionOptions();
    $class = $db::class;
    $competing = new $class($class::open($options), $options);
    $transaction = $competing->startTransaction();
    $competing->query('SELECT id FROM {entity_test_rev} WHERE id = :id FOR UPDATE', [':id' => $record->id()]);
    $pgsql = $db->driver() === 'pgsql';
    if ($pgsql) {
      $db->query("SET lock_timeout = '100ms'");
    }
    else {
      $db->query('SET innodb_lock_wait_timeout = 1');
    }
    try {
      $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
      $this->fail('The other connection must exclude this writer.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Account issuance failed; no assignment was committed.', $error->getMessage());
      $this->assertSame(0, $this->rows('account_registry'));
      $this->assertTrue($this->reload($record)->get('account_number')->isEmpty());
    }
    finally {
      $transaction->rollBack();
      $db->query($pgsql ? "SET lock_timeout = '0'" : 'SET innodb_lock_wait_timeout = 50');
    }
    $number = $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
    $this->assertSame($number, $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
  }

  /**
   * Failed final COMMIT clears the assignment and permits a clean retry.
   */
  public function testAccountDeferredCommitFailureRecovers(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred commit constraints require PostgreSQL.');
    }
    $record = $this->record();
    $db->query('CREATE TABLE {account_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {account_evidence} ADD CONSTRAINT deferred_account FOREIGN KEY (subject_id) REFERENCES {account_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->writer->issue((int) $record->id(), 'synthetic-request-0001');
      $this->fail('A failed COMMIT must not return an issued number.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Account issuance failed; no assignment was committed.', $error->getMessage());
      $this->assertSame(0, $this->rows('account_registry'));
      $this->assertSame(0, $this->rows('account_evidence'));
      $this->assertSame(0, $this->rows('account_requests'));
      $cached = $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->load($record->id());
      $this->assertInstanceOf(ContentEntityInterface::class, $cached);
      $this->assertTrue($cached->get('account_number')->isEmpty());
    }
    finally {
      $db->query('ALTER TABLE {account_evidence} DROP CONSTRAINT deferred_account');
    }
    $this->assertNotSame('', $this->writer->issue((int) $record->id(), 'synthetic-request-0001'));
    $this->assertSame(1, $this->rows('account_registry'));
  }

  /**
   * Imports a historical value without exercising the guarded assignment path.
   */
  private function seedLegacy(ContentEntityInterface $record, string $number): void {
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['account_number' => $number])->condition('id', $record->id())->execute();
    }
    $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->resetCache();
  }

  /**
   * Issuance evaluates current stored eligibility after its subject lock.
   */
  public function testAccountLockedEligibilityRefreshesCache(): void {
    $record = $this->record();
    $this->reload($record);
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['user_id' => 0])->condition('id', $record->id())->execute();
    }
    $denied = FALSE;
    try {
      $this->writer->issue((int) $record->id(), 'synthetic-cache-request');
    }
    catch (\RuntimeException $error) {
      $this->assertStringContainsString('not eligible', $error->getPrevious()?->getMessage() ?? '');
      $denied = TRUE;
    }
    $this->assertTrue($denied, 'A cached eligible subject must not authorize issuance.');
    $this->assertSame(0, $this->rows('account_registry'));
    $this->assertSame(0, $this->rows('account_requests'));
    $this->assertSame(0, $this->rows('account_evidence'));
  }

  /**
   * Ordinary saves cannot restore a cached prior account identity.
   */
  public function testAccountLockedIdentityRefreshesCache(): void {
    $record = $this->record();
    $this->writer->issue((int) $record->id(), 'synthetic-identity-cache');
    $record = $this->reload($record);
    $other = $this->createUser([], 'other-subject');
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['user_id' => $other->id()])->condition('id', $record->id())->execute();
    }
    $denied = FALSE;
    try {
      $record->set('name', 'Stale ordinary save')->save();
    }
    catch (EntityStorageException $error) {
      $this->assertStringContainsString('another identity', $error->getMessage());
      $denied = TRUE;
    }
    $this->assertTrue($denied, 'A cached prior identity must not be restored.');
    $this->assertSame((int) $other->id(), (int) $db->select('entity_test_rev')->fields('entity_test_rev', ['user_id'])->condition('id', $record->id())->execute()->fetchField());
    $this->assertSame(1, $this->rows('account_registry'));
    $this->assertSame(1, $this->rows('account_evidence'));
  }

  /**
   * Creates one independently owned revisioned subject.
   */
  private function record(): ContentEntityInterface {
    $record = $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->create([
      'name' => 'Synthetic account',
      'user_id' => $this->container->get('current_user')->id(),
    ]);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('The fixture must create content records.');
    }
    $record->save();
    return $record;
  }

  /**
   * Reads the committed entity without a stale object cache.
   */
  private function reload(ContentEntityInterface $record): ContentEntityInterface {
    $current = $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->loadUnchanged($record->id());
    if (!$current instanceof ContentEntityInterface) {
      throw new \LogicException('The fixture record is unavailable.');
    }
    return $current;
  }

  /**
   * Counts actual persisted SQL rows.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

}
