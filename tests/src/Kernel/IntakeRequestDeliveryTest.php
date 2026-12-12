<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\RequestDelivery;
use Drupal\agency_intake\Exception\UncertainRequestDelivery;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Component\Serialization\PhpSerialize;
use Drupal\Core\KeyValueStore\KeyValueDatabaseFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * Durable receipts prevent duplicate remote creates across worker attempts.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeRequestDeliveryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Marker visibility survives lost advisory leases and repeated queue items.
   */
  public function testReceiptExcludesConcurrentAndRepeatedCreates(): void {
    $store = (new KeyValueDatabaseFactory(new PhpSerialize(), $this->container->get('database')))->get('synthetic_delivery');
    $lock = $this->container->get('lock');
    $worker = new RequestDelivery($store, $lock, new NullLogger(), 'synthetic_delivery:');
    $db = $this->container->get('database');
    $options = $db->getConnectionOptions();
    $class = $db::class;
    $other = new $class($class::open($options), $options);
    $otherStore = (new KeyValueDatabaseFactory(new PhpSerialize(), $other))->get('synthetic_delivery');
    $otherWorker = new RequestDelivery($otherStore, $lock, new NullLogger(), 'synthetic_delivery:');
    $creates = 0;
    $prepare = static fn () => ['subject' => 'A private request'];
    $audit = static function (): void {};
    $create = function () use ($store, $otherStore, $lock, $otherWorker, &$creates, $prepare, $audit): string {
      $creates++;
      $this->assertSame(RequestDelivery::PENDING_MARKER, $store->get('42'));
      $this->assertSame(RequestDelivery::PENDING_MARKER, $otherStore->get('42'));
      $lock->release('synthetic_delivery:42');
      $otherWorker->process('42', $prepare, static function (): string {
        throw new \LogicException('A second worker must not create a request.');
      }, $audit);
      return 'CASE-42';
    };
    $worker->process('42', $prepare, $create, $audit);
    $worker->process('42', $prepare, $create, $audit);
    $this->assertSame(1, $creates);
    $this->assertSame('CASE-42', $store->get('42'));
    $worker->process('43', static fn () => NULL, static function (): string {
      throw new \LogicException('An ineligible source must not create a request.');
    }, $audit);
    $this->assertFalse($store->has('43'));
  }

  /**
   * Uncertain transport and late evidence failures retain duplicate protection.
   */
  public function testFailureClassificationPreservesReceipts(): void {
    $store = (new KeyValueDatabaseFactory(new PhpSerialize(), $this->container->get('database')))->get('synthetic_delivery');
    $worker = new RequestDelivery($store, $this->container->get('lock'), new NullLogger(), 'synthetic_delivery:');
    $prepare = static fn () => ['subject' => 'A private request'];
    $audit = static function (): void {};
    try {
      $worker->process('1', $prepare, static function (): string {
        throw new UncertainRequestDelivery('No confirmed response.');
      }, $audit);
      $this->fail('An uncertain transport must report uncertainty.');
    }
    catch (UncertainRequestDelivery) {
      $this->assertSame(RequestDelivery::PENDING_MARKER, $store->get('1'));
    }
    try {
      $worker->process('2', $prepare, static function (): string {
        throw new \LogicException('Rejected before creation.');
      }, $audit);
      $this->fail('A definitive transport rejection must propagate.');
    }
    catch (\LogicException $error) {
      $this->assertSame('Rejected before creation.', $error->getMessage());
      $this->assertFalse($store->has('2'));
    }
    try {
      $worker->process('3', $prepare, static fn () => 'CASE-3', static function (string $event): void {
        if ($event === 'intake.delivered') {
          throw new \LogicException('Required evidence unavailable.');
        }
      });
      $this->fail('A late local failure must report uncertainty.');
    }
    catch (UncertainRequestDelivery $error) {
      $this->assertSame('Required evidence unavailable.', $error->getPrevious()->getMessage());
      $this->assertSame('CASE-3', $store->get('3'));
    }
    foreach (['1', '3'] as $key) {
      $worker->process($key, $prepare, static function (): string {
        throw new \LogicException('Reconciliation must not create another request.');
      }, $audit);
    }
    $worker->process('2', $prepare, static fn () => 'CASE-2', $audit);
    $this->assertSame('CASE-2', $store->get('2'));
  }

  /**
   * Operator recovery clears only pending markers so one create can complete.
   */
  public function testRecoveredPendingAllowsSingleRetry(): void {
    $store = (new KeyValueDatabaseFactory(new PhpSerialize(), $this->container->get('database')))->get('synthetic_delivery');
    $worker = new RequestDelivery($store, $this->container->get('lock'), new NullLogger(), 'synthetic_delivery:');
    $prepare = static fn () => ['subject' => 'A private request'];
    $audit = static function (): void {};
    $creates = 0;
    try {
      $worker->process('9', $prepare, static function () use (&$creates): string {
        $creates++;
        throw new UncertainRequestDelivery('Synthetic timeout.');
      }, $audit);
      $this->fail('Uncertain transport must retain the pending marker.');
    }
    catch (UncertainRequestDelivery) {
      $this->assertSame(RequestDelivery::PENDING_MARKER, $store->get('9'));
    }
    $this->assertFalse($worker->recover('missing'));
    $store->set('8', 'CASE-8');
    $this->assertFalse($worker->recover('8'));
    $this->assertSame('CASE-8', $store->get('8'));
    $this->assertTrue($worker->recover('9'));
    $this->assertFalse($store->has('9'));
    $worker->process('9', $prepare, static function () use (&$creates): string {
      $creates++;
      return 'CASE-9';
    }, $audit);
    $worker->process('9', $prepare, static function () use (&$creates): string {
      $creates++;
      return 'CASE-DUPLICATE';
    }, $audit);
    $this->assertSame(2, $creates);
    $this->assertSame('CASE-9', $store->get('9'));
  }

}
