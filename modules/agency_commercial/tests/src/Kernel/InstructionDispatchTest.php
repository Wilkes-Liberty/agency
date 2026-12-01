<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_commercial\Kernel;

use Drupal\agency_commercial\InstructionDispatch;
use Drupal\agency_commercial\InstructionReleasePolicy;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Connection;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves durable claims and actual audit rollback on independent connections.
 *
 * Failure cases precede implementation: foreign or altered source, concurrent
 * release, audit insertion failure before/after sending, late stale outcomes,
 * terminal retry, uncommitted outer transaction, and malformed outcome data.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class InstructionDispatchTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'agency', 'agency_commercial'];

  private const ID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

  private const ACCEPTED = [
    'state' => 'accepted',
    'reason' => NULL,
    'obligation_id' => 'synthetic-obligation',
    'obligation_version' => 1,
  ];

  /**
   * Simulates an actual required evidence insertion outage.
   */
  private bool $auditUnavailable = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $schema = $this->container->get('database')->schema();
    $schema->createTable('dispatch_source', [
      'fields' => [
        'id' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
        'version' => ['type' => 'int', 'not null' => TRUE],
        'profile_id' => ['type' => 'int', 'not null' => TRUE],
        'digest' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'instruction' => ['type' => 'text', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $schema->createTable('dispatch_attempt', [
      'fields' => [
        'instruction_id' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
        'state' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE],
        'attempts' => ['type' => 'int', 'not null' => TRUE],
        'changed' => ['type' => 'int', 'not null' => TRUE],
        'command_key' => ['type' => 'varchar', 'length' => 128],
        'outcome' => ['type' => 'varchar', 'length' => 64],
        'obligation_id' => ['type' => 'varchar', 'length' => 128],
        'obligation_version' => ['type' => 'int'],
      ],
      'primary key' => ['instruction_id'],
    ]);
    $schema->createTable('dispatch_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'state' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $database = $this->container->get('database');
    $database->insert('dispatch_source')->fields([
      'id' => self::ID,
      'version' => 1,
      'profile_id' => 7,
      'digest' => hash('sha256', '{"synthetic":true}'),
      'instruction' => '{"synthetic":true}',
    ])->execute();
    $database->insert('dispatch_attempt')->fields([
      'instruction_id' => self::ID,
      'state' => 'held',
      'attempts' => 0,
      'changed' => 1000,
    ])->execute();
  }

  /**
   * A normalized alternative-engine acceptance must commit the same workflow.
   *
   * Failure case: a core policy interpreting absent HTTP status as transport
   * uncertainty prevents a different engine from accepting a valid obligation.
   */
  public function testNormalizedEngineAcceptanceWithoutHttpStatus(): void {
    $claim = $this->dispatch()->claim(7, self::ID, 1000);
    // Synthetic alternative wire shape; its adapter owns this translation.
    $wire = ['result' => ['reference' => 'alternate-obligation', 'revision' => 3]];
    $outcome = [
      'state' => 'accepted',
      'reason' => NULL,
      'obligation_id' => $wire['result']['reference'],
      'obligation_version' => $wire['result']['revision'],
    ];
    $decision = (new InstructionReleasePolicy())->release([
      'permitted' => TRUE,
      'enrolled' => TRUE,
      'https' => TRUE,
      'environment_match' => TRUE,
      'instruction_id' => self::ID,
      'profile_match' => TRUE,
      'digest_match' => TRUE,
      'state' => 'held',
      'claim_audit' => TRUE,
      'outcome_audit' => TRUE,
      'outcome' => $outcome,
    ]);
    $this->assertSame(['state' => 'accepted', 'reason' => NULL], $decision);
    $this->dispatch()->record($claim, $outcome, 1001);
    $this->assertSame('accepted', $this->row()['state']);
    $this->assertSame('alternate-obligation', $this->row()['obligation_id']);
    $this->assertSame(3, (int) $this->row()['obligation_version']);
    $this->refused(fn() => $this->dispatch()->claim(7, self::ID, 1400), 'not_releasable');
  }

  /**
   * Fresh connections observe the committed claim and cannot claim it twice.
   */
  public function testCommittedClaimAndConcurrentRefusal(): void {
    $claim = $this->dispatch()->claim(7, self::ID, 1000);
    $connection = Database::getConnection()->getConnectionOptions();
    Database::addConnectionInfo('dispatch_observer', 'default', $connection);
    try {
      $other = Database::getConnection('default', 'dispatch_observer');
      $this->assertSame('sending', $other->select('dispatch_attempt', 'd')->fields('d', ['state'])->execute()->fetchField());
      $this->assertSame(1, (int) $other->select('dispatch_evidence', 'e')->countQuery()->execute()->fetchField());
      $this->refused(fn() => $this->dispatch($other)->claim(7, self::ID, 1001), 'in_progress');
    }
    finally {
      Database::closeConnection('default', 'dispatch_observer');
      Database::removeConnection('dispatch_observer');
    }
    $this->dispatch()->record($claim, self::ACCEPTED, 1002);
    $this->assertSame('accepted', $this->row()['state']);
    $this->refused(fn() => $this->dispatch()->claim(7, self::ID, 1400), 'not_releasable');
  }

  /**
   * A row locked by another connection cannot be claimed until it is released.
   */
  public function testIndependentConnectionLockBlocksClaim(): void {
    $database = $this->container->get('database');
    Database::addConnectionInfo('dispatch_locker', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'dispatch_locker');
    $transaction = $other->startTransaction();
    $lock = $other->select('dispatch_attempt', 'd')->fields('d');
    $lock->condition('instruction_id', self::ID);
    $lock->forUpdate();
    $lock->execute()->fetchAssoc();
    $pgsql = $database->driver() === 'pgsql';
    $database->query($pgsql ? "SET lock_timeout = '100ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    try {
      $this->refused(fn() => $this->dispatch()->claim(7, self::ID, 1000), 'claim_unrecorded');
      $this->assertSame('held', $this->row()['state']);
      $this->assertSame(0, (int) $this->row()['attempts']);
    }
    finally {
      $transaction->rollBack();
      $database->query($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
      Database::closeConnection('default', 'dispatch_locker');
      Database::removeConnection('dispatch_locker');
    }
    $this->assertSame(1, $this->dispatch()->claim(7, self::ID, 1001)['attempt']);
  }

  /**
   * A real failed evidence insert rolls back claim and outcome writes.
   */
  public function testEvidenceFailureRollsBackClaimAndOutcome(): void {
    $this->auditUnavailable = TRUE;
    $this->refused(fn() => $this->dispatch()->claim(7, self::ID, 1000), 'claim_unrecorded');
    $this->assertSame('held', $this->row()['state']);
    $this->assertSame(0, (int) $this->row()['attempts']);
    $this->assertNull($this->row()['command_key']);
    $this->auditUnavailable = FALSE;
    $claim = $this->dispatch()->claim(7, self::ID, 1001);
    $this->auditUnavailable = TRUE;
    $this->refused(fn() => $this->dispatch()->record($claim, self::ACCEPTED, 1002), 'outcome_unrecorded');
    $this->assertSame('sending', $this->row()['state']);
    $this->assertNull($this->row()['obligation_id']);
    $this->assertSame(['sending'], $this->container->get('database')->select('dispatch_evidence', 'e')->fields('e', ['state'])->execute()->fetchCol());
    $this->auditUnavailable = FALSE;
    $retry = $this->dispatch()->claim(7, self::ID, 1301);
    $this->assertSame($claim['command_key'], $retry['command_key']);
    $this->dispatch()->record($retry, self::ACCEPTED, 1302);
    $this->assertSame('accepted', $this->row()['state']);
  }

  /**
   * An expired sender cannot complete a replacement claim using the same key.
   */
  public function testLateOutcomeCannotOverwriteReplacementAttempt(): void {
    $first = $this->dispatch()->claim(7, self::ID, 1000);
    $second = $this->dispatch()->claim(7, self::ID, 1300);
    $this->assertSame($first['command_key'], $second['command_key']);
    $this->refused(fn() => $this->dispatch()->record($first, self::ACCEPTED, 1301), 'outcome_unrecorded');
    $this->assertSame('sending', $this->row()['state']);
    $this->assertSame(2, (int) $this->row()['attempts']);
    $this->dispatch()->record($second, self::ACCEPTED, 1302);
    $this->assertSame('accepted', $this->row()['state']);
  }

  /**
   * Missing, foreign and altered source facts never authorize dispatch.
   */
  public function testSourceScopeAndDigestAreRechecked(): void {
    $this->refused(fn() => $this->dispatch()->claim(8, self::ID, 1000), 'not_found');
    $this->refused(fn() => $this->dispatch()->claim(7, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 1000), 'not_found');
    $this->container->get('database')->update('dispatch_source')->fields(['instruction' => '{}'])->execute();
    $this->refused(fn() => $this->dispatch()->claim(7, self::ID, 1000), 'not_found');
    $this->assertSame('held', $this->row()['state']);
    $this->assertSame(0, (int) $this->row()['attempts']);
  }

  /**
   * An outer transaction cannot turn an uncommitted claim into send authority.
   */
  public function testUncommittedParentCannotAuthorizeSending(): void {
    $transaction = $this->container->get('database')->startTransaction();
    try {
      $this->refused(fn() => $this->dispatch()->claim(7, self::ID, 1000), 'outer_transaction');
      $this->assertSame('held', $this->row()['state']);
    }
    finally {
      $transaction->rollBack();
    }
  }

  /**
   * Unrecognized outcome fields and changed claim scope never reach storage.
   */
  public function testMalformedOutcomeAndForgedClaimRefuse(): void {
    $claim = $this->dispatch()->claim(7, self::ID, 1000);
    $this->refused(fn() => $this->dispatch()->record($claim, self::ACCEPTED + ['token' => 'synthetic-secret'], 1001), 'invalid_outcome');
    $large = self::ACCEPTED;
    $large['obligation_version'] = 2147483648;
    $this->refused(fn() => $this->dispatch()->record($claim, $large, 1001), 'invalid_outcome');
    $forged = $claim;
    $forged['profile_id'] = 8;
    $this->refused(fn() => $this->dispatch()->record($forged, self::ACCEPTED, 1001), 'outcome_unrecorded');
    $this->assertSame('sending', $this->row()['state']);
    $this->assertNull($this->row()['obligation_id']);
  }

  /**
   * A pre-send failure cannot erase possible delivery by an earlier attempt.
   */
  public function testRetryPreservesPriorDeliveryUncertainty(): void {
    $database = $this->container->get('database');
    foreach (['held' => 'failed', 'uncertain' => 'uncertain', 'sending' => 'uncertain'] as $prior => $expected) {
      $database->update('dispatch_attempt')->fields(['state' => $prior, 'changed' => 1000])->execute();
      $claim = $this->dispatch()->claim(7, self::ID, 1400);
      $this->dispatch()->record($claim, [
        'state' => 'failed',
        'reason' => 'token_refused',
        'obligation_id' => NULL,
        'obligation_version' => NULL,
      ], 1401);
      $this->assertSame($expected, $this->row()['state']);
      $this->assertSame('token_refused', $this->row()['outcome']);
      $this->assertSame($expected, $database->select('dispatch_evidence', 'e')->fields('e', ['state'])->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchField());
    }
  }

  /**
   * A deferred evidence failure preserves the error and connection reuse.
   */
  public function testDeferredEvidenceCommitFailure(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred constraints are a PostgreSQL boundary.');
    }
    $database->query('CREATE TABLE {dispatch_commit_control} (id INT UNIQUE DEFERRABLE INITIALLY DEFERRED)');
    $database->insert('dispatch_commit_control')->fields(['id' => 1])->execute();
    $failState = 'sending';
    $callbacks = new \ArrayObject();
    $store = new InstructionDispatch($database, 'dispatch_source', 'dispatch_attempt', 'synthetic-release.', function (array $claim, array $outcome) use ($database, &$failState, $callbacks): void {
      $database->transactionManager()->addPostTransactionCallback(static function (bool $success) use ($callbacks): void {
        $callbacks->append($success);
      });
      $database->insert('dispatch_evidence')->fields(['state' => $outcome['state']])->execute();
      if ($outcome['state'] === $failState) {
        $database->insert('dispatch_commit_control')->fields(['id' => 1])->execute();
      }
    });
    $this->refused(fn() => $store->claim(7, self::ID, 1000), 'claim_unrecorded');
    $this->assertFalse($database->inTransaction());
    $this->assertSame([FALSE], $callbacks->getArrayCopy());
    $this->assertSame('held', $this->row()['state']);
    $this->assertNull($this->row()['command_key']);
    $failState = 'accepted';
    $claim = $store->claim(7, self::ID, 1001);
    $this->refused(fn() => $store->record($claim, self::ACCEPTED, 1002), 'outcome_unrecorded');
    $this->assertFalse($database->inTransaction());
    $this->assertSame([FALSE, TRUE, FALSE], $callbacks->getArrayCopy());
    $this->assertSame('sending', $this->row()['state']);
    $this->assertNull($this->row()['obligation_id']);
    $this->assertSame(['sending'], $database->select('dispatch_evidence', 'e')->fields('e', ['state'])->execute()->fetchCol());
    $failState = '';
    $retry = $store->claim(7, self::ID, 1301);
    $this->assertSame($claim['command_key'], $retry['command_key']);
    $store->record($retry, self::ACCEPTED, 1302);
    $this->assertSame('accepted', $this->row()['state']);
    $this->assertSame([FALSE, TRUE, FALSE, TRUE, TRUE], $callbacks->getArrayCopy());
  }

  /**
   * Builds the real store with an evidence writer on the same connection.
   */
  private function dispatch(?Connection $database = NULL): InstructionDispatch {
    $database ??= $this->container->get('database');
    return new InstructionDispatch($database, 'dispatch_source', 'dispatch_attempt', 'synthetic-release.', function (array $claim, array $outcome) use ($database): void {
      $database->insert('dispatch_evidence')->fields([
        'state' => $this->auditUnavailable ? NULL : $outcome['state'],
      ])->execute();
    });
  }

  /**
   * Reads fresh persisted state rather than service caches.
   */
  private function row(): array {
    return $this->container->get('database')->select('dispatch_attempt', 'd')->fields('d')->execute()->fetchAssoc();
  }

  /**
   * Requires a stable failure reason without catching test assertion failures.
   */
  private function refused(\Closure $operation, string $reason): void {
    try {
      $operation();
    }
    catch (\LogicException | \RuntimeException $error) {
      $this->assertSame($reason, $error->getMessage());
      return;
    }
    $this->fail('Expected refusal: ' . $reason);
  }

}
