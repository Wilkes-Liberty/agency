<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_engagement\TimeEntryReads;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies private current/historical reads over installed revision storage.
 *
 * Failure modes: foreign revisions, stale owners, unassigned or changed actors,
 * unbounded/voided listings, changed source during projection, failed scopes
 * and savepoints that commit their caller's transaction.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class EngagementEntryReadsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'entity_test', 'agency', 'agency_engagement',
    'agency_time_reads_test',
  ];

  /**
   * Independent current identity and assignment fixtures.
   */
  private int $actor = 7;
  /**
   * Current account permission may be withdrawn independently of the record.
   */
  private bool $allowed = TRUE;
  /**
   * Current contributor assignments, separate from account permissions.
   */
  private array $engagements = [31];

  /**
   * Inject a change after a source was selected, before it can be returned.
   */
  private ?\Closure $duringProjection = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    if ($this->container->get('database')->driver() === 'mysql') {
      $this->container->get('database')->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
  }

  /**
   * Historical selection belongs to the current authorized entry only.
   */
  public function testTimeReadHistory(): void {
    $entry = $this->entry();
    $id = (int) $entry->id();
    $old = (int) $entry->getRevisionId();
    $entry->setNewRevision(TRUE);
    $entry->set('name', 'Corrected private work')->save();
    self::assertSame('Corrected private work', $this->reader()->read($id)['name']);
    self::assertSame('Original private work', $this->reader()->read($id, $old)['name']);
    $foreign = $this->entry();
    $this->expectException(AccessDeniedHttpException::class);
    $this->reader()->read($id, (int) $foreign->getRevisionId());
  }

  /**
   * Current role, assignment and ownership all remain necessary.
   */
  public function testTimeReadCurrentAuthority(): void {
    $entry = $this->entry();
    $reader = $this->reader();
    foreach (['identity', 'assignment', 'owner', 'missing'] as $case) {
      $this->allowed = $case !== 'identity';
      $this->engagements = $case === 'assignment' ? [] : [31];
      $this->actor = $case === 'owner' ? 8 : 7;
      try {
        $reader->read($case === 'missing' ? 999999 : (int) $entry->id());
        self::fail('Unavailable private entry was disclosed.');
      }
      catch (AccessDeniedHttpException) {
        self::assertFalse($this->container->get('database')->inTransaction());
      }
    }
  }

  /**
   * Every page keeps contributor, engagement, voiding and cursor predicates.
   */
  public function testTimeReadListingBounds(): void {
    $first = $this->entry();
    $last = $this->entry();
    $this->entry(['user_id' => 8]);
    $this->entry(['engagement' => 32]);
    $this->entry(['voided' => TRUE]);
    $reader = $this->reader();
    self::assertSame([(int) $first->id()], array_column($reader->listing(31, 0, 1), 'id'));
    self::assertSame([(int) $last->id()], array_column($reader->listing(31, (int) $first->id(), 1), 'id'));
    self::assertCount(2, $reader->listing(31));
    self::assertSame([], $reader->listing(31, (int) $last->id()));
    foreach ([[-1, 1], [0, 0], [0, 101]] as [$after, $limit]) {
      try {
        $reader->listing(31, $after, $limit);
        self::fail('Unbounded listing was accepted.');
      }
      catch (\InvalidArgumentException) {
        self::assertFalse($this->container->get('database')->inTransaction());
      }
    }
  }

  /**
   * Daily and weekly pages filter before pagination and hide the lookahead.
   */
  public function testDatedEntryPages(): void {
    $reader = $this->reader(['entry_date' => 'name']);
    $day = '2028-02-29';
    $last = '2028-03-06';
    foreach ([
      ['name' => '2028-02-28'],
      ['name' => '2028-03-07'],
      ['user_id' => 8],
      ['engagement' => 32],
      ['voided' => TRUE],
    ] as $excluded) {
      $this->entry($excluded + ['name' => $day]);
    }
    $ids = [];
    for ($i = 0; $i < 100; $i++) {
      $ids[] = (int) $this->entry(['name' => $day])->id();
    }
    $extra = (int) $this->entry(['name' => $last])->id();
    $calls = 0;
    $this->duringProjection = function () use (&$calls): void {
      $calls++;
    };
    $page = $reader->page(31, 0, 100, $day, $last);
    self::assertTrue($page['more']);
    self::assertSame($ids, array_column($page['entries'], 'id'));
    self::assertSame(100, (int) $calls);
    $tail = $reader->page(31, end($ids), 100, $day, $last);
    self::assertFalse($tail['more']);
    self::assertSame([$extra], array_column($tail['entries'], 'id'));
    self::assertSame(['entries' => [], 'more' => FALSE], $reader->page(31, end($ids), 100, $day, $day));
    foreach ([
      [NULL, $day],
      [$day, NULL],
      [$last, $day],
      [$day, '2028-03-07'],
      ['2028-02-30', $last],
      ['2028-2-29', $last],
    ] as [$from, $through]) {
      try {
        $reader->page(31, 0, 100, $from, $through);
        self::fail('Invalid date window was accepted.');
      }
      catch (\InvalidArgumentException) {
        self::assertSame(101, $calls);
      }
    }
    $this->expectException(\InvalidArgumentException::class);
    $this->reader()->page(31, 0, 100, $day, $last);
  }

  /**
   * Moving a later selected entry within the week invalidates the whole page.
   */
  public function testDatedEntryMovement(): void {
    $this->entry(['name' => '2028-02-29']);
    $id = (int) $this->entry(['name' => '2028-03-01'])->id();
    $database = $this->container->get('database');
    $this->duringProjection = function () use ($database, $id): void {
      $database->update('entity_test_rev')->fields(['name' => '2028-03-02'])->condition('id', $id)->execute();
    };
    $this->expectException(AccessDeniedHttpException::class);
    $this->reader(['entry_date' => 'name'])->page(31, 0, 100, '2028-02-29', '2028-03-06');
  }

  /**
   * Warm entities cannot retain an old contributor after a persisted change.
   */
  public function testTimeReadPersistedOwner(): void {
    $entry = $this->entry();
    $reader = $this->reader();
    $id = (int) $entry->id();
    self::assertSame($id, $reader->read($id)['id']);
    $database = $this->container->get('database');
    $database->update('entity_test_rev')->fields(['user_id' => 8])->condition('id', $id)->execute();
    $this->expectException(AccessDeniedHttpException::class);
    $reader->read($id);
  }

  /**
   * A selected non-default revision must survive projection unchanged.
   */
  public function testTimeReadHistoricalDrift(): void {
    $entry = $this->entry();
    $id = (int) $entry->id();
    $revision = (int) $entry->getRevisionId();
    $entry->setNewRevision(TRUE);
    $entry->set('name', 'Current work')->save();
    $database = $this->container->get('database');
    foreach (['mutation', 'deletion'] as $change) {
      $this->duringProjection = function () use ($database, $revision, $change): void {
        if ($change === 'mutation') {
          $database->update('entity_test_rev_revision')->fields(['name' => 'Changed history'])->condition('revision_id', $revision)->execute();
        }
        else {
          $database->delete('entity_test_rev_revision')->condition('revision_id', $revision)->execute();
        }
      };
      try {
        $this->reader()->read($id, $revision);
        self::fail('Changed or deleted history was disclosed.');
      }
      catch (AccessDeniedHttpException) {
        self::assertSame('Original private work', $database->select('entity_test_rev_revision', 'r')->fields('r', ['name'])->condition('revision_id', $revision)->execute()->fetchField());
      }
    }
  }

  /**
   * A transaction-only override cannot hide behind the session default.
   */
  public function testTimeReadTransactionIsolationOverride(): void {
    $entry = $this->entry();
    $database = $this->container->get('database');
    if ($database->driver() === 'mysql') {
      $database->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $outer = $database->startTransaction();
    if ($database->driver() === 'pgsql') {
      // PostgreSQL's Drupal query wrapper adds an exception savepoint; SET
      // TRANSACTION must address the actual root, outside that subtransaction.
      $client = $database->getClientConnection();
      self::assertInstanceOf(\PDO::class, $client);
      $client->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $database->select('entity_test_rev')->countQuery()->execute()->fetchField();
    try {
      try {
        $this->reader()->read((int) $entry->id());
        self::fail('Transaction-only repeatable snapshot was accepted.');
      }
      catch (\LogicException $error) {
        self::assertStringContainsString('current', $error->getMessage());
        self::assertTrue($database->inTransaction());
      }
    }
    finally {
      $outer->rollBack();
    }
  }

  /**
   * A prepared result never escapes changed authority or changed source.
   */
  public function testTimeReadProjectionDrift(): void {
    $entry = $this->entry();
    foreach (['actor', 'assignment', 'source'] as $change) {
      $this->actor = 7;
      $this->engagements = [31];
      $this->duringProjection = function () use ($change, $entry): void {
        if ($change === 'actor') {
          $this->actor = 8;
        }
        elseif ($change === 'assignment') {
          $this->engagements = [];
        }
        else {
          $this->container->get('database')->update('entity_test_rev')->fields(['name' => 'Changed during read'])->condition('id', $entry->id())->execute();
        }
      };
      try {
        $this->reader()->listing(31);
        self::fail('Changed read authority or source was disclosed.');
      }
      catch (AccessDeniedHttpException) {
        self::assertSame('Original private work', $this->container->get('database')->select('entity_test_rev')->fields('entity_test_rev', ['name'])->condition('id', $entry->id())->execute()->fetchField());
      }
    }
  }

  /**
   * Projection errors roll back their scope and an outer owner keeps control.
   */
  public function testTimeReadScopeRollback(): void {
    $entry = $this->entry();
    $this->duringProjection = function () use ($entry): void {
      $this->container->get('database')->update('entity_test_rev')->fields(['name' => 'Failed projection'])->condition('id', $entry->id())->execute();
      throw new \RuntimeException('Synthetic projection failure.');
    };
    try {
      $this->reader()->read((int) $entry->id());
      self::fail('Failed projection returned.');
    }
    catch (\RuntimeException $error) {
      self::assertSame('Synthetic projection failure.', $error->getMessage());
    }
    $this->duringProjection = NULL;
    self::assertSame('Original private work', $this->reader()->read((int) $entry->id())['name']);
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    $created = $this->entry();
    if ($database->driver() === 'mysql') {
      try {
        $this->reader()->read((int) $created->id());
        self::fail('An unverifiable MySQL outer transaction was accepted.');
      }
      catch (\LogicException $error) {
        self::assertStringContainsString('owned MySQL root', $error->getMessage());
      }
    }
    else {
      self::assertSame((int) $created->id(), $this->reader()->read((int) $created->id())['id']);
    }
    self::assertTrue($database->inTransaction());
    $outer->rollBack();
    self::assertSame(1, (int) $database->select('entity_test_rev')->countQuery()->execute()->fetchField());
  }

  /**
   * A failed root commit cannot return a prepared private projection.
   */
  public function testTimeReadDeferredCommit(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'pgsql') {
      $this->markTestSkipped('PostgreSQL deferred constraints require PostgreSQL.');
    }
    $entry = $this->entry();
    $database->schema()->createTable('time_read_evidence', [
      'fields' => ['record_id' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $database->query('ALTER TABLE {time_read_evidence} ADD CONSTRAINT time_read_record FOREIGN KEY (record_id) REFERENCES {entity_test_rev} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->duringProjection = function () use ($database): void {
        $database->insert('time_read_evidence')->fields(['record_id' => 999999])->execute();
      };
      try {
        $this->reader()->read((int) $entry->id());
        self::fail('A deferred read failure returned private work.');
      }
      catch (\Exception $error) {
        self::assertStringContainsString('time_read_record', $error->getMessage());
        self::assertSame(0, (int) $database->select('time_read_evidence')->countQuery()->execute()->fetchField());
        self::assertFalse($database->inTransaction());
      }
      $this->duringProjection = NULL;
      self::assertSame((int) $entry->id(), $this->reader()->read((int) $entry->id())['id']);
    }
    finally {
      $database->query('ALTER TABLE {time_read_evidence} DROP CONSTRAINT IF EXISTS time_read_record');
    }
  }

  /**
   * A caller's old repeatable snapshot cannot supply current private fields.
   */
  public function testTimeReadRejectsOldSnapshot(): void {
    $database = $this->container->get('database');
    $entry = $this->entry();
    $prefix = $database->driver() === 'mysql'
      ? 'SET SESSION TRANSACTION ISOLATION LEVEL '
      : 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL ';
    $database->query($prefix . 'REPEATABLE READ');
    $outer = $database->startTransaction();
    $database->select('entity_test_rev')->countQuery()->execute()->fetchField();
    try {
      try {
        $this->reader()->read((int) $entry->id());
        self::fail('A prior repeatable snapshot was treated as current.');
      }
      catch (\LogicException $error) {
        self::assertStringContainsString('current', $error->getMessage());
        self::assertTrue($database->inTransaction());
      }
    }
    finally {
      $outer->rollBack();
      $database->query($prefix . 'READ COMMITTED');
    }
  }

  /**
   * Creates a real revisioned synthetic entry.
   */
  private function entry(array $values = []): EntityTestRev {
    $entry = EntityTestRev::create($values + [
      'name' => 'Original private work',
      'engagement' => 31,
      'user_id' => 7,
    ]);
    $entry->save();
    return $entry;
  }

  /**
   * Uses current synthetic authority and an installed revisioned mapping.
   */
  private function reader(array $mapping = []): TimeEntryReads {
    return new TimeEntryReads(
      $this->container->get('database'),
      $this->container->get('entity_type.manager'),
      $mapping + [
        'type' => 'entity_test_rev',
        'engagement' => 'engagement',
        'contributor' => 'user_id',
        'voided' => 'voided',
      ],
      function (): void {
        self::assertTrue($this->container->get('database')->inTransaction());
      },
      function (): int {
        if (!$this->allowed) {
          throw new AccessDeniedHttpException();
        }
        return $this->actor;
      },
      function (int $engagement): void {
        if (!in_array($engagement, $this->engagements, TRUE)) {
          throw new AccessDeniedHttpException();
        }
      },
      function ($record): array {
        $result = ['id' => (int) $record->id(), 'name' => $record->label()];
        if ($this->duringProjection) {
          ($this->duringProjection)();
        }
        return $result;
      },
    );
  }

}
