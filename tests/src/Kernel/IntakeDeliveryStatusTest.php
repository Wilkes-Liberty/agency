<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\DeliveryStatus;
use Drupal\agency_intake\RequestDelivery;
use Drupal\Component\Serialization\PhpSerialize;
use Drupal\Core\KeyValueStore\KeyValueDatabaseFactory;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Delivery marker reads without payload leakage or key forgery.
 *
 * Failure modes: absent ids, pending markers, withheld non-keys, invalid
 * external keys, non-submission store keys and pending list caps.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeDeliveryStatusTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Reader over durable synthetic delivery markers.
   */
  private DeliveryStatus $status;

  /**
   * Writable marker collection shared with {@see RequestDelivery}.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueStoreInterface
   */
  private $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->store = (new KeyValueDatabaseFactory(
      new PhpSerialize(),
      $this->container->get('database'),
    ))->get('synthetic_delivery_status');
    $this->status = new DeliveryStatus($this->store);
  }

  /**
   * Lookup classifies absent, pending, delivered and withheld values.
   */
  public function testLookupClassifiesMarkersWithoutPayload(): void {
    $this->assertSame([
      'status' => DeliveryStatus::ABSENT,
      'external_key' => NULL,
      'withheld' => FALSE,
    ], $this->status->lookup(9));
    $this->store->set('9', RequestDelivery::PENDING_MARKER);
    $this->assertSame([
      'status' => DeliveryStatus::PENDING,
      'external_key' => NULL,
      'withheld' => FALSE,
    ], $this->status->lookup(9));
    $this->store->set('9', 'CASE-9');
    $this->assertSame([
      'status' => DeliveryStatus::DELIVERED,
      'external_key' => 'CASE-9',
      'withheld' => FALSE,
    ], $this->status->lookup(9));
    $this->store->set('9', 'https://example.test/browse/CASE-9');
    $this->assertSame([
      'status' => DeliveryStatus::DELIVERED,
      'external_key' => NULL,
      'withheld' => TRUE,
    ], $this->status->lookup(9));
    $this->expectException(\InvalidArgumentException::class);
    $this->status->lookup(0);
  }

  /**
   * External-key lookup requires an exact plain key and skips junk rows.
   */
  public function testLookupByExternalKeyIsExact(): void {
    $this->store->set('noise', 'CASE-7');
    $this->store->set('7', 'CASE-7');
    $this->store->set('8', 'https://example.test/CASE-7');
    $this->assertSame([
      'status' => DeliveryStatus::DELIVERED,
      'submission' => 7,
      'external_key' => 'CASE-7',
      'withheld' => FALSE,
    ], $this->status->lookupByExternalKey('CASE-7'));
    $this->assertSame([
      'status' => DeliveryStatus::ABSENT,
      'submission' => NULL,
      'external_key' => NULL,
      'withheld' => FALSE,
    ], $this->status->lookupByExternalKey('CASE-missing'));
    try {
      $this->status->lookupByExternalKey('https://example.test/CASE-7');
      $this->fail('URLs must not be accepted as external keys.');
    }
    catch (\InvalidArgumentException) {
      // Exact plain keys remain required; URL shapes stay refused.
    }
  }

  /**
   * Pending lists stay bounded, ordered and ignore delivered rows.
   */
  public function testListPendingIsBoundedAndOrdered(): void {
    $this->store->set('30', RequestDelivery::PENDING_MARKER);
    $this->store->set('4', 'CASE-4');
    $this->store->set('12', RequestDelivery::PENDING_MARKER);
    $this->store->set('bad', RequestDelivery::PENDING_MARKER);
    $this->assertSame([12, 30], $this->status->listPending());
    for ($id = 100; $id < 100 + DeliveryStatus::PENDING_LIST_LIMIT + 5; $id++) {
      $this->store->set((string) $id, RequestDelivery::PENDING_MARKER);
    }
    $pending = $this->status->listPending();
    $this->assertCount(DeliveryStatus::PENDING_LIST_LIMIT, $pending);
    $this->assertSame(12, $pending[0]);
    $this->assertLessThan($pending[1], $pending[0]);
  }

}
