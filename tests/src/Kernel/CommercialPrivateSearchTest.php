<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\Search\PrivateRecordSearch;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Exercises bounded private search against independently persisted records.
 *
 * Failure modes: hidden/stale matches leak, denied hits displace visible pages,
 * repeated candidates consume pages, scan work is unbounded, provider failures
 * become empty success, and credential withdrawal preserves partial results.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialPrivateSearchTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'entity_test', 'agency', 'agency_commercial'];

  /**
   * Current independent authorization.
   */
  private bool $allowed = TRUE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
  }

  /**
   * Reads current storage and excludes an old indexed title after an edit.
   */
  public function testPersistedSearchMetadata(): void {
    $record = EntityTest::create(['name' => 'Original']);
    $record->save();
    $candidate = $this->candidate((int) $record->id(), 'Original');
    $search = $this->search(static fn() => [$candidate]);
    self::assertCount(1, $search->search('Original')['hits']);
    $this->container->get('database')->update('entity_test')->fields(['name' => 'Current'])->condition('id', $record->id())->execute();
    self::assertSame(['hits' => [], 'has_more' => FALSE], $search->search('Original'));
    $candidate = $this->candidate((int) $record->id(), 'Current');
    self::assertSame('Current', $this->search(static fn() => [$candidate])->search('Current')['hits'][0]['title']);
  }

  /**
   * Excludes undeclared matching fields and types even on unfiltered reads.
   */
  public function testPrivateCandidateAllowlist(): void {
    $record = EntityTest::create(['name' => 'Visible']);
    $record->save();
    $candidate = $this->candidate((int) $record->id(), 'Visible');
    $unmapped = new PrivateRecordSearch(['other'], static fn() => TRUE, static fn() => [$candidate], static fn() => [
      'entity_type' => 'entity_test',
      'id' => (string) $record->id(),
    ] + $candidate['indexed']);
    self::assertSame([], $unmapped->search('')['hits']);
    $candidate['indexed']['notes'] = 'Private';
    self::assertSame([], $this->search(static fn() => [$candidate])->search('Private')['hits']);
  }

  /**
   * Pagination counts authorized distinct hits after denied candidates.
   */
  public function testPrivatePaginationAndDuplicateHits(): void {
    $visible = [];
    for ($id = 0; $id < 27; $id++) {
      $record = EntityTest::create(['name' => 'Visible ' . $id]);
      $record->save();
      $visible[] = $this->candidate((int) $record->id(), $record->label());
    }
    $denied = array_fill(0, 100, $this->candidate(9999, 'Hidden'));
    $calls = [];
    $search = $this->search(static function ($keys, $filters, $offset, $limit) use ($denied, $visible, &$calls) {
      $calls[] = [$offset, $limit];
      return $offset === 0 ? $denied : [$visible[0], ...$visible];
    });
    $first = $search->search('');
    self::assertCount(25, $first['hits']);
    self::assertTrue($first['has_more']);
    self::assertSame(['hits', 'has_more'], array_keys($first));
    self::assertSame([[0, 100], [100, 100]], $calls);
    $second = $search->search('', [], 2);
    self::assertCount(2, $second['hits']);
    self::assertSame('Visible 25', $second['hits'][0]['title']);
    self::assertFalse($second['has_more']);
  }

  /**
   * A denied index has a fixed candidate ceiling and no hidden totals.
   */
  public function testPrivateCandidateCeiling(): void {
    $calls = 0;
    $search = $this->search(function () use (&$calls) {
      $calls++;
      return array_fill(0, 100, $this->candidate(9999, 'Hidden'));
    });
    self::assertSame(['hits' => [], 'has_more' => FALSE], $search->search(''));
    self::assertSame(20, $calls);
  }

  /**
   * Invalid queries and oversized provider responses fail without disclosure.
   */
  public function testPrivateSearchBounds(): void {
    $calls = 0;
    $search = $this->search(static function () use (&$calls) {
      $calls++;
      return [];
    });
    foreach ([['', ['secret' => 'value'], 1], ['', [], 21], [str_repeat('a', 201), [], 1]] as $args) {
      try {
        $search->search(...$args);
        self::fail('An invalid query reached the provider.');
      }
      catch (\InvalidArgumentException) {
        self::assertSame(0, $calls);
      }
    }
    $this->expectException(\LengthException::class);
    $this->search(fn() => array_fill(0, 101, $this->candidate(9999, 'Hidden')))->search('');
  }

  /**
   * A provider outage is an error, never a successful empty result.
   */
  public function testPrivateProviderFailure(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Synthetic backend unavailable');
    $this->search(static fn() => throw new \RuntimeException('Synthetic backend unavailable'))->search('');
  }

  /**
   * Losing authorization during the backend read refuses the whole response.
   */
  public function testPrivateAuthorizationWithdrawal(): void {
    $search = $this->search(function () {
      $this->allowed = FALSE;
      return [];
    });
    $this->expectException(AccessDeniedHttpException::class);
    $search->search('');
  }

  /**
   * Supplies explicit backend and fresh storage adapters.
   */
  private function search(\Closure $fetch): PrivateRecordSearch {
    return new PrivateRecordSearch(['record'], fn(): bool => $this->allowed, $fetch, function (int $id): ?array {
      $storage = $this->container->get('entity_type.manager')->getStorage('entity_test');
      $storage->resetCache([$id]);
      $record = $storage->loadUnchanged($id);
      return $record ? ['entity_type' => 'entity_test', 'id' => (string) $id] + $this->metadata($record->label()) : NULL;
    });
  }

  /**
   * Supplies a synthetic indexed candidate independently of current storage.
   */
  private function candidate(int $id, string $title): array {
    return ['key' => (string) $id, 'subject' => $id, 'indexed' => $this->metadata($title)];
  }

  /**
   * Fixed non-financial metadata only.
   */
  private function metadata(string $title): array {
    return [
      'title' => $title,
      'record_type' => 'record',
      'owner' => 0,
      'stage' => '',
      'next_action_at' => 0,
      'changed' => 1,
    ];
  }

}
