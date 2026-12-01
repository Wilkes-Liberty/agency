<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_workforce\SignedDocument\DocumentState;
use Drupal\agency_workforce\SignedDocument\StateMachine;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Real SQL state and lease qualification over an explicit installed mapping.
 *
 * Failure modes: stale CAS, illegal edges, expired forward progress, competing
 * lease holders, premature reclaim/revoke, terminal slot leaks and rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class SignedDocumentStateStorageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_workforce'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('database')->schema()->createTable('signed_state_fixture', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'state' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'expires_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'open_slot' => ['type' => 'varchar', 'length' => 64],
        'lease_until' => ['type' => 'int', 'size' => 'big'],
        'lease_file_hash' => ['type' => 'varchar', 'length' => 64],
        'file_sha256' => ['type' => 'varchar', 'length' => 64],
        'signed_at' => ['type' => 'int', 'size' => 'big'],
        'signer_count' => ['type' => 'int'],
        'idempotency_key' => ['type' => 'varchar', 'length' => 64],
      ],
      'primary key' => ['id'],
    ]);
  }

  /**
   * Illegal and stale requests cannot bypass the one-row expected-state CAS.
   */
  public function testSignedStateCas(): void {
    $id = $this->mapping();
    $machine = $this->machine();
    self::assertFalse($machine->transition($id, 'pending', 'attached'));
    self::assertTrue($machine->transition($id, 'pending', 'notified', ['idempotency_key' => 'fixture-retry-key']));
    self::assertFalse($machine->transition($id, 'pending', 'failed'));
    self::assertFalse($machine->transition(999999, 'pending', 'notified'));
    self::assertSame('notified', $this->row($id)['state']);
    self::assertSame('fixture-retry-key', $this->row($id)['idempotency_key']);
  }

  /**
   * Database-clock expiry prevents forward work while permitting termination.
   */
  public function testSignedStateExpiry(): void {
    $id = $this->mapping(['expires_at' => 1]);
    self::assertFalse($this->machine()->transition($id, 'pending', 'notified'));
    self::assertTrue($this->machine()->revoke($id));
    self::assertNull($this->row($id)['open_slot']);
    self::assertFalse($this->machine()->revoke($id));
  }

  /**
   * One live lease excludes a second claim and premature termination.
   */
  public function testSignedStateLease(): void {
    $id = $this->mapping(['state' => 'verified']);
    $machine = $this->machine();
    self::assertTrue($machine->acquireAttachLease($id, str_repeat('a', 64)));
    self::assertGreaterThan(time(), (int) $this->row($id)['lease_until']);
    self::assertFalse($machine->acquireAttachLease($id, str_repeat('b', 64)));
    self::assertFalse($machine->revoke($id));
    self::assertFalse($machine->transition($id, 'attaching', 'dead'));
    self::assertSame(str_repeat('a', 64), $this->row($id)['lease_file_hash']);
    self::assertTrue($machine->transition($id, 'attaching', 'failed'));
    self::assertSame('occupied', $this->row($id)['open_slot']);
  }

  /**
   * Expired leases recover only while the mapping itself remains unexpired.
   */
  public function testSignedStateReclaim(): void {
    $id = $this->mapping(['state' => 'attaching', 'lease_until' => 1]);
    self::assertTrue($this->machine()->acquireAttachLease($id, str_repeat('b', 64)));
    self::assertSame(str_repeat('b', 64), $this->row($id)['lease_file_hash']);
    $expired = $this->mapping(['state' => 'attaching', 'lease_until' => 1, 'expires_at' => 1]);
    self::assertFalse($this->machine()->acquireAttachLease($expired, str_repeat('c', 64)));
    self::assertTrue($this->machine()->revoke($expired));
    $absent = $this->mapping(['state' => 'attaching']);
    self::assertFalse($this->machine()->acquireAttachLease($absent, str_repeat('d', 64)));
    self::assertTrue($this->machine()->revoke($absent));
  }

  /**
   * Terminal slot release participates in the caller's transaction rollback.
   */
  public function testSignedStateRollback(): void {
    $id = $this->mapping(['state' => 'attaching']);
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    self::assertTrue($this->machine()->transition($id, 'attaching', 'attached'));
    self::assertNull($this->row($id)['open_slot']);
    self::assertTrue($database->inTransaction());
    $outer->rollBack();
    self::assertSame('attaching', $this->row($id)['state']);
    self::assertSame('occupied', $this->row($id)['open_slot']);
  }

  /**
   * An independent connection cannot acquire an uncommitted winning lease.
   */
  public function testSignedStateConcurrentLease(): void {
    $id = $this->mapping(['state' => 'verified']);
    $database = $this->container->get('database');
    Database::addConnectionInfo('signed_contender', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'signed_contender');
    $other->query($other->driver() === 'pgsql' ? "SET lock_timeout = '250ms'" : 'SET innodb_lock_wait_timeout = 1');
    $outer = $database->startTransaction();
    try {
      self::assertTrue($this->machine()->acquireAttachLease($id, str_repeat('a', 64)));
      try {
        (new StateMachine($other, 'signed_state_fixture'))->acquireAttachLease($id, str_repeat('b', 64));
        self::fail('Concurrent uncommitted lease was available.');
      }
      catch (DatabaseExceptionWrapper $error) {
        self::assertMatchesRegularExpression('/lock timeout|Lock wait timeout/', $error->getMessage());
      }
      TransactionScope::commit($outer);
      self::assertFalse((new StateMachine($other, 'signed_state_fixture'))->acquireAttachLease($id, str_repeat('b', 64)));
      self::assertSame(str_repeat('a', 64), $this->row($id)['lease_file_hash']);
    }
    finally {
      $outer?->rollBack();
      Database::closeConnection('default', 'signed_contender');
    }
  }

  /**
   * Supplemental evidence cannot rewrite identity or state/lease controls.
   */
  public function testSignedStateProtectedColumns(): void {
    $id = $this->mapping();
    foreach (['id', 'expires_at', 'state', 'lease_until', 'open_slot'] as $column) {
      try {
        $this->machine()->transition($id, 'pending', 'notified', [$column => 1]);
        self::fail('Protected mapping column was writable.');
      }
      catch (\InvalidArgumentException) {
        self::assertSame('pending', $this->row($id)['state']);
      }
    }
  }

  /**
   * An invalid table name is refused before any SQL can be prepared.
   */
  public function testSignedStateMapping(): void {
    $this->expectException(\InvalidArgumentException::class);
    new StateMachine($this->container->get('database'), 'bad table');
  }

  /**
   * Inserts a synthetic mapping with a database-clock future deadline.
   */
  private function mapping(array $values = []): int {
    $database = $this->container->get('database');
    $now = $database->query($database->driver() === 'pgsql' ? 'SELECT EXTRACT(EPOCH FROM CLOCK_TIMESTAMP())' : 'SELECT UNIX_TIMESTAMP()')->fetchField();
    return (int) $database->insert('signed_state_fixture')->fields($values + [
      'state' => DocumentState::PENDING,
      'expires_at' => (int) $now + 3600,
      'open_slot' => 'occupied',
    ])->execute();
  }

  /**
   * Reads physical state without entity cache mediation.
   */
  private function row(int $id): array {
    return $this->container->get('database')->select('signed_state_fixture', 's')->fields('s')->condition('id', $id)->execute()->fetchAssoc();
  }

  /**
   * Supplies an explicit installed table to the portable owner.
   */
  private function machine(): StateMachine {
    return new StateMachine($this->container->get('database'), 'signed_state_fixture');
  }

}
