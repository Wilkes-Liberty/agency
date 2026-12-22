<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\HygieneReview;
use Drupal\agency_commercial\OpportunityQueueFilter;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies bounded review checkpoints over real entities and key/value state.
 *
 * Failure modes: unbounded new records, partial counts after a failed batch,
 * leaked billing counts, ignored backoff/disable policy, changed thresholds,
 * conflicting workers and incorrect active/parked/due queue predicates.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialHygieneReviewTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_record_validation_test', 'agency_hygiene_test',
  ];

  /**
   * Controllable clock.
   */
  private int $now = 1800000000;

  /**
   * Installed runtime settings.
   */
  private array $settings = ['batch_size' => 1, 'stalled_days' => 30];

  /**
   * Current status viewer permissions.
   */
  private bool $mayView = TRUE;

  /**
   * Current billing count visibility permission.
   */
  private bool $mayViewBilling = FALSE;

  /**
   * Required current profile validation failure.
   */
  private bool $profileFails = FALSE;

  /**
   * Observe lock cleanup on ordinary and failure paths.
   */
  private int $released = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test', 'entity_test_rev'] as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * Failure preserves the previous complete checkpoint and resumes once fixed.
   */
  public function testHygieneBoundedRecoveryAndPrivacy(): void {
    for ($i = 0; $i < 3; $i++) {
      $this->opportunity();
    }
    EntityTest::create(['name' => 'Missing billing facts'])->save();
    $store = $this->store();
    $previous = ['completed_at' => 1, 'counts' => ['due' => 0]];
    $store->set('review', ['last_success' => $previous]);
    $review = $this->review();
    $review->run();
    $state = $store->get('review');
    $this->assertSame('running', $state['status']);
    $this->assertSame(2, $state['work']['counts']['opportunities']);
    $this->assertSame($previous, $state['last_success']);
    $this->opportunity();
    $this->assertArrayNotHasKey('work', $review->status());
    $this->now += 60;
    $review->run();
    $this->assertSame('profiles', $store->get('review')['work']['phase']);
    $this->profileFails = TRUE;
    $this->now += 60;
    $review->run();
    $failed = $store->get('review');
    $this->assertSame('failed', $failed['status']);
    $this->assertSame(1, $failed['attempts']);
    $this->assertSame($previous, $failed['last_success']);
    $this->assertSame(0, $failed['work']['counts']['billing_profiles']);
    $review->run();
    $this->assertSame($failed, $store->get('review'));
    $this->now += 60;
    $review->run();
    $this->assertSame(2, $store->get('review')['attempts']);
    $this->assertSame($this->now + 120, $store->get('review')['next_run']);
    $this->profileFails = FALSE;
    $this->now += 120;
    $review->run();
    $complete = $store->get('review');
    $this->assertSame('complete', $complete['status']);
    $this->assertArrayNotHasKey('work', $complete);
    $this->assertSame(3, $complete['last_success']['counts']['opportunities']);
    $this->assertSame(1, $complete['last_success']['counts']['billing_profiles']);
    $this->assertSame(1, $complete['last_success']['counts']['billing_incomplete']);
    $this->assertArrayNotHasKey('billing_profiles', $review->status()['last_success']['counts']);
    $this->mayViewBilling = TRUE;
    $this->assertSame(1, $review->status()['last_success']['counts']['billing_incomplete']);
    $review->run();
    $this->assertSame($complete, $store->get('review'));
    $this->assertGreaterThan(0, $this->released);
    $this->mayView = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $review->status();
  }

  /**
   * Disabled review does no work; a changed threshold restarts bounded counts.
   */
  public function testHygieneDisableAndChangedThreshold(): void {
    for ($i = 0; $i < 5; $i++) {
      $this->opportunity();
    }
    $review = $this->review();
    $this->settings['enabled'] = FALSE;
    $review->run();
    $this->assertNull($this->store()->get('review'));
    $this->assertFalse($review->status()['enabled']);
    $this->assertSame(0, $this->released);
    $this->settings['enabled'] = TRUE;
    $review->run();
    $this->assertSame(2, $this->store()->get('review')['work']['counts']['opportunities']);
    $this->settings['stalled_days'] = 60;
    $this->now += 60;
    $review->run();
    $this->assertSame(60, $this->store()->get('review')['work']['stalled_days']);
    $this->assertSame(2, $this->store()->get('review')['work']['counts']['opportunities']);
  }

  /**
   * Retried failures cap backoff without losing the prior successful result.
   */
  public function testHygieneBackoffCeiling(): void {
    EntityTest::create(['name' => 'Missing billing facts'])->save();
    $this->profileFails = TRUE;
    $this->settings['batch_size'] = 100;
    $review = $this->review();
    for ($i = 0; $i < 10; $i++) {
      $review->run();
      $state = $this->store()->get('review');
      $this->assertSame('failed', $state['status']);
      $this->assertLessThanOrEqual(3600, $state['next_run'] - $this->now);
      $this->now = $state['next_run'];
    }
    $this->assertSame(7, $state['attempts']);
    $this->assertSame(10, $this->released);
  }

  /**
   * A warm entity cache cannot replace current profile facts in the count.
   */
  public function testHygieneRefreshesProfiles(): void {
    $profile = EntityTest::create(['name' => 'Missing billing facts']);
    $profile->save();
    $this->container->get('entity_type.manager')->getStorage('entity_test')->load($profile->id());
    $this->container->get('database')->update('entity_test')->fields(['name' => 'Complete billing facts'])->condition('id', $profile->id())->execute();
    $this->settings['batch_size'] = 100;
    $this->review()->run();
    $state = $this->store()->get('review');
    $this->assertSame('complete', $state['status']);
    $this->assertSame(1, $state['last_success']['counts']['billing_profiles']);
    $this->assertSame(0, $state['last_success']['counts']['billing_incomplete']);
  }

  /**
   * An independent installed lock holder prevents all cursor/count writes.
   */
  public function testHygieneIndependentLock(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Session advisory lock adapter requires PostgreSQL.');
    }
    Database::addConnectionInfo('hygiene_competitor', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'hygiene_competitor');
    $other->query('SELECT pg_advisory_lock(987654321)');
    try {
      $this->review()->run();
      $this->assertNull($this->store()->get('review'));
      $this->assertSame(0, $this->released);
    }
    finally {
      $other->query('SELECT pg_advisory_unlock(987654321)');
      Database::closeConnection('default', 'hygiene_competitor');
      Database::removeConnection('hygiene_competitor');
    }
    $this->review()->run();
    $this->assertSame('complete', $this->store()->get('review')['status']);
    $this->assertSame(1, $this->released);
  }

  /**
   * Queue filtering preserves a caller scope and separates parked/won records.
   */
  public function testHygieneQueuePredicates(): void {
    $this->opportunity('inbound', $this->now - 40 * 86400);
    $this->opportunity('parked', $this->now - 40 * 86400);
    $this->opportunity('won', $this->now - 40 * 86400);
    $this->opportunity('inbound', $this->now, '2099-01-01T00:00:00');
    $filter = new OpportunityQueueFilter();
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    foreach (['all' => 4, 'due' => 1, 'parked_due' => 1, 'stalled' => 1, 'active' => 2] as $name => $expected) {
      $query = $filter->query($storage, $name, $this->now, 30)->accessCheck(FALSE);
      $this->assertCount($expected, $query->execute());
      $query->condition('id', 9999);
      $this->assertSame([], $query->execute());
    }
    // Existing query roots cannot enter the API. Scope uses its AND root.
    $outside = $storage->getQuery('OR')->accessCheck(FALSE)->condition('id', 9999);
    try {
      // Deliberately wrong input exercises the native type boundary.
      // @phpstan-ignore argument.type
      $filter->query($outside, 'due', $this->now, 30);
      $this->fail('An arbitrary query root must not enter the filter.');
    }
    catch (\TypeError) {
      $this->assertSame([], $outside->execute());
    }
    $this->expectException(\InvalidArgumentException::class);
    $filter->query($storage, 'unknown', $this->now, 30);
  }

  /**
   * An unrelated edit cannot reset mapped stage age at the threshold.
   */
  public function testStageAgeAfterEdit(): void {
    foreach ([0, 1] as $offset) {
      EntityTestRev::create([
        'name' => 'Edited opportunity',
        'stage' => 'qualified',
        'changed' => $this->now,
        'stage_started' => $this->now - 30 * 86400 + $offset,
      ])->save();
    }
    $this->settings['batch_size'] = 100;
    $review = $this->review([
      'opportunities' => ['type' => 'entity_test_rev', 'stage_entered_field' => 'stage_started'],
      'profiles' => ['type' => 'entity_test'],
    ]);
    $review->run();
    self::assertSame(1, $review->status()['last_success']['counts']['stalled']);
  }

  /**
   * Trusted mapping scope excludes foreign records from bounds and counts.
   */
  public function testHygieneScopedMapping(): void {
    $this->opportunity();
    EntityTestRev::create([
      'name' => 'Outside this installation',
      'stage' => 'inbound',
      'next_action_at' => '2026-01-01T00:00:00',
      'changed' => 1,
    ])->save();
    EntityTest::create(['name' => 'Missing billing facts'])->save();
    EntityTest::create(['name' => 'Outside this installation'])->save();
    $this->settings['batch_size'] = 100;
    foreach ([NULL, 'unbounded', ['name' => ['outside']]] as $invalid) {
      try {
        $this->review([
          'opportunities' => ['type' => 'entity_test_rev', 'conditions' => $invalid],
          'profiles' => ['type' => 'entity_test'],
        ]);
        $this->fail('Malformed trusted scope must not silently widen the review.');
      }
      catch (\InvalidArgumentException $error) {
        $this->assertSame('Invalid hygiene scope.', $error->getMessage());
      }
    }
    $review = $this->review([
      'opportunities' => ['type' => 'entity_test_rev', 'conditions' => ['name' => 'Synthetic opportunity']],
      'profiles' => ['type' => 'entity_test', 'conditions' => ['name' => 'Missing billing facts']],
    ]);
    $review->run();
    $state = $this->store()->get('review');
    $this->assertSame('complete', $state['status']);
    $this->assertSame(1, $state['last_success']['counts']['opportunities']);
    $this->assertSame(1, $state['last_success']['counts']['due']);
    $this->assertSame(0, $state['last_success']['counts']['stalled']);
    $this->assertSame(1, $state['last_success']['counts']['billing_profiles']);
    $this->assertSame(1, $state['last_success']['counts']['billing_incomplete']);
  }

  /**
   * Stores a real synthetic opportunity without host storage or services.
   */
  private function opportunity(string $stage = 'inbound', ?int $changed = NULL, string $due = '2026-01-01T00:00:00'): void {
    $record = EntityTestRev::create([
      'name' => 'Synthetic opportunity',
      'stage' => $stage,
      'next_action_at' => $due,
      'changed' => $changed ?? $this->now,
    ]);
    $record->save();
  }

  /**
   * Uses Drupal's installed persistent key/value store.
   */
  private function store(): KeyValueStoreInterface {
    return $this->container->get('keyvalue')->get('synthetic_hygiene');
  }

  /**
   * Real entities and persistence with explicit current authorization adapters.
   */
  private function review(?array $mapping = NULL): HygieneReview {
    $db = $this->container->get('database');
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(fn(): int => $this->now);
    return new HygieneReview($this->container->get('entity_type.manager'), $this->store(), $clock,
      $mapping ?? ['opportunities' => ['type' => 'entity_test_rev'], 'profiles' => ['type' => 'entity_test']],
      fn(): array => $this->settings,
      static fn(): bool => $db->driver() === 'pgsql' ? (bool) $db->query('SELECT pg_try_advisory_lock(987654321)')->fetchField() : TRUE,
      function () use ($db): void {
        $this->released++;
        if ($db->driver() === 'pgsql') {
          $db->query('SELECT pg_advisory_unlock(987654321)');
        }
      },
      function (ContentEntityInterface $profile): bool {
        if ($this->profileFails) {
          throw new \LogicException('Synthetic profile validation failed.');
        }
        return $profile->label() === 'Missing billing facts';
      },
      fn(bool $billing): bool => $billing ? $this->mayViewBilling : $this->mayView,
      new NullLogger(),
    );
  }

}
