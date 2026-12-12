<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\Exception\IntakeRefusal;
use Drupal\agency_intake\SqlDispatchKeyStore;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Durable dispatch-key occupancy and digest fencing on real SQL.
 *
 * Failure modes: empty identity, sent replay, digest rebound, digest
 * mismatch, remember without reserve, competing inserts and persistence
 * failures.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeSqlDispatchKeyStoreTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Writer over actual SQL dispatch-key storage.
   */
  private SqlDispatchKeyStore $keys;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('database')->schema()->createTable('intake_dispatch_keys', [
      'fields' => [
        'dispatch_key' => [
          'type' => 'varchar',
          'length' => 191,
          'not null' => TRUE,
        ],
        'intent_digest' => [
          'type' => 'varchar',
          'length' => 191,
          'not null' => TRUE,
        ],
        'occupancy' => [
          'type' => 'varchar',
          'length' => 32,
          'not null' => TRUE,
          'default' => 'reserved',
        ],
      ],
      'primary key' => ['dispatch_key'],
      'unique keys' => ['intent_digest' => ['intent_digest']],
    ]);
    $this->keys = $this->store($this->container->get('database'));
  }

  /**
   * First reserve sticks; same digest retries stay reserved then uncertain.
   */
  public function testReserveRetryAndOccupancyTransitions(): void {
    $this->keys->reserve('intake.dispatch.a', 'digest-a');
    $this->assertSame('reserved', $this->keys->occupancy('intake.dispatch.a'));
    $this->keys->reserve('intake.dispatch.a', 'digest-a');
    $this->keys->rememberUncertain('intake.dispatch.a');
    $this->assertSame('uncertain', $this->keys->occupancy('intake.dispatch.a'));
    $this->keys->reserve('intake.dispatch.a', 'digest-a');
    $this->keys->rememberSent('intake.dispatch.a');
    $this->assertSame('sent', $this->keys->occupancy('intake.dispatch.a'));
    $this->assertNull($this->keys->occupancy(NULL));
    $this->assertNull($this->keys->occupancy(''));
    $this->assertNull($this->keys->occupancy('missing'));
  }

  /**
   * Sent keys, rebound digests and digest mismatches share not_found.
   */
  public function testSentAndDigestConflictsAreNotFound(): void {
    $this->keys->reserve('intake.dispatch.a', 'digest-a');
    $this->keys->rememberSent('intake.dispatch.a');
    $this->assertRefusal(fn () => $this->keys->reserve('intake.dispatch.a', 'digest-a'));
    $this->keys->reserve('intake.dispatch.b', 'digest-b');
    $this->assertRefusal(fn () => $this->keys->reserve('intake.dispatch.b', 'digest-other'));
    $this->assertRefusal(fn () => $this->keys->reserve('intake.dispatch.c', 'digest-b'));
    $this->assertRefusal(fn () => $this->keys->reserve('', 'digest-z'));
    $this->assertRefusal(fn () => $this->keys->reserve('intake.dispatch.z', ''));
    $this->assertRefusal(fn () => $this->keys->reserve(str_repeat('k', 192), 'digest-z'));
  }

  /**
   * Remember requires a prior reserve; missing keys stay not_found.
   */
  public function testRememberWithoutReserveIsNotFound(): void {
    $this->assertRefusal(fn () => $this->keys->rememberUncertain('intake.dispatch.missing'));
    $this->assertRefusal(fn () => $this->keys->rememberSent('intake.dispatch.missing'));
    $this->assertNull($this->keys->occupancy('intake.dispatch.missing'));
  }

  /**
   * Independent connections cannot bind one digest to two keys.
   */
  public function testCompetingConnectionsPreserveDigestBinding(): void {
    $db = $this->container->get('database');
    $options = $db->getConnectionOptions();
    $class = $db::class;
    $other = $this->store(new $class($class::open($options), $options));
    $this->keys->reserve('intake.dispatch.a', 'digest-shared');
    $this->assertRefusal(fn () => $other->reserve('intake.dispatch.b', 'digest-shared'));
    $other->reserve('intake.dispatch.a', 'digest-shared');
    $this->assertSame('reserved', $other->occupancy('intake.dispatch.a'));
    $this->assertNull($other->occupancy('intake.dispatch.b'));
  }

  /**
   * Invalid table mappings fail closed before any write.
   */
  public function testInvalidTableMappingIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    new SqlDispatchKeyStore($this->container->get('database'), 'Bad-Table');
  }

  /**
   * Failed persistence must throw instead of pretending occupancy changed.
   */
  public function testPersistenceFailureIsVisible(): void {
    $this->keys->reserve('intake.dispatch.a', 'digest-a');
    $this->container->get('database')->schema()->dropTable('intake_dispatch_keys');
    $this->expectException(DatabaseExceptionWrapper::class);
    $this->keys->reserve('intake.dispatch.b', 'digest-b');
  }

  /**
   * Constructs an independent store over the same mapped table.
   */
  private function store(Connection $database): SqlDispatchKeyStore {
    return new SqlDispatchKeyStore($database, 'intake_dispatch_keys');
  }

  /**
   * Asserts a callable refuses with the shared not_found body.
   */
  private function assertRefusal(callable $call): void {
    try {
      $call();
      $this->fail('Dispatch-key conflict must be refused.');
    }
    catch (IntakeRefusal $exception) {
      $this->assertSame(IntakeRefusal::NOT_FOUND, $exception->reason);
      $this->assertSame([
        'outcome' => 'refused',
        'reason' => IntakeRefusal::NOT_FOUND,
      ], $exception->outcome());
    }
  }

}
