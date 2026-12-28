<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\OpportunityConversion;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies conversion over real revisions, contacts, accounts and evidence.
 *
 * Failure cases: denied or revoked authority, stale/source stage mismatch,
 * conflicting replay or contact link, invalid document, account/evidence
 * rollback, deferred commit failure and an independent writer lock.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialConversionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_conversion_test',
  ];

  /**
   * Current authorization supplied by the host.
   */
  private bool $allowed = TRUE;

  /**
   * Current client eligibility supplied by the host.
   */
  private bool $eligible = TRUE;

  /**
   * Required evidence outage injection.
   */
  private bool $evidenceFails = FALSE;

  /**
   * Synthetic installed client.
   */
  private User $client;

  /**
   * Synthetic qualified document with a pinned real revision.
   */
  private EntityTestRev $document;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test', 'entity_test_rev'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->client = User::create(['name' => 'Synthetic client', 'status' => 1]);
    $this->client->save();
    $this->document = EntityTestRev::create(['name' => 'Qualified signed document']);
    $this->document->save();
    $schema = $this->container->get('database')->schema();
    $schema->createTable('conversion_accounts', [
      'fields' => [
        'client_id' => ['type' => 'int', 'not null' => TRUE],
        'request_key' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
      ],
      'primary key' => ['client_id'],
    ]);
    $schema->createTable('conversion_evidence', [
      'fields' => ['record_id' => ['type' => 'int', 'not null' => TRUE]],
    ]);
  }

  /**
   * A win commits once and an exact retry keeps every original identity.
   */
  public function testConversionCommitsAndReplaysOnce(): void {
    $contact = $this->contact();
    $source = $this->source([$contact]);
    $revision = (int) $source->getRevisionId();
    $won = $this->convert($source);
    $this->assertSame('won', $won->get('stage')->value);
    $this->assertSame($source->uuid(), $won->uuid());
    $this->assertNotSame($revision, (int) $won->getRevisionId());
    $this->assertSame((int) $this->document->getRevisionId(), (int) $won->get('sow_revision')->value);
    $this->assertSame((int) $this->client->id(), (int) $this->fresh('entity_test', $contact->id())->get('client_user')->target_id);
    $retry = $this->convert($source);
    $this->assertSame($won->getRevisionId(), $retry->getRevisionId());
    $this->assertSame(1, $this->rows('conversion_accounts'));
    $this->assertSame(2, $this->rows('conversion_evidence'));
  }

  /**
   * Current operator and client eligibility are rechecked even on a replay.
   */
  public function testConversionRechecksCurrentAuthority(): void {
    $source = $this->source();
    $this->allowed = FALSE;
    $this->refused(fn() => $this->convert($source), AccessDeniedHttpException::class);
    $this->assertSame(0, $this->rows('conversion_accounts'));
    $this->allowed = TRUE;
    $this->convert($source);
    $this->eligible = FALSE;
    $this->refused(fn() => $this->convert($source), \InvalidArgumentException::class);
    $this->assertSame(1, $this->rows('conversion_accounts'));
  }

  /**
   * A stale token or incomplete stage cannot issue an account or win.
   */
  public function testConversionRefusesStaleAndWrongStage(): void {
    $source = $this->source();
    $this->refused(fn() => $this->writer()->convert((int) $source->id(), (int) $source->getRevisionId() + 1, (int) $this->client->id(), (int) $this->document->id(), 'synthetic-request'), \LogicException::class);
    $source->set('stage', 'qualified')->save();
    $this->refused(fn() => $this->convert($source), \LogicException::class);
    $this->assertSame(0, $this->rows('conversion_accounts'));
    $this->assertSame(0, $this->rows('conversion_evidence'));
  }

  /**
   * An established conversion cannot be retried with another document.
   */
  public function testConversionRefusesConflictingReplay(): void {
    $source = $this->source();
    $won = $this->convert($source);
    $this->refused(fn() => $this->writer()->convert((int) $source->id(), (int) $source->getRevisionId(), (int) $this->client->id(), 9999, 'synthetic-request'), \LogicException::class);
    $this->assertSame($won->getRevisionId(), $this->fresh('entity_test_rev', $source->id())->getRevisionId());
    $this->assertSame(1, $this->rows('conversion_accounts'));
  }

  /**
   * Unqualified documents fail before a conversion can persist.
   */
  public function testConversionRefusesUnqualifiedDocument(): void {
    $source = $this->source();
    $this->refused(fn() => $this->writer()->convert((int) $source->id(), (int) $source->getRevisionId(), (int) $this->client->id(), 9999, 'synthetic-request'), \InvalidArgumentException::class);
    $this->assertSame('sow', $this->fresh('entity_test_rev', $source->id())->get('stage')->value);
    $this->assertSame(0, $this->rows('conversion_accounts'));
  }

  /**
   * A conflicting second contact rolls back the first link, win and account.
   */
  public function testConversionContactConflictRollsBackAllWrites(): void {
    $first = $this->contact();
    $second = $this->contact();
    $second->set('client_user', 9999)->save();
    $source = $this->source([$first, $second]);
    $error = $this->refused(fn() => $this->convert($source), \LogicException::class);
    $this->assertStringContainsString('existing client link', $error->getMessage());
    $this->assertSame('sow', $this->cached('entity_test_rev', $source->id())->get('stage')->value);
    $this->assertTrue($this->cached('entity_test', $first->id())->get('client_user')->isEmpty());
    $this->assertSame(0, $this->rows('conversion_accounts'));
    $this->assertSame(0, $this->rows('conversion_evidence'));
  }

  /**
   * Required evidence failure rolls back the account and observed win.
   */
  public function testConversionEvidenceFailureRollsBack(): void {
    $source = $this->source();
    $this->evidenceFails = TRUE;
    $this->refused(fn() => $this->convert($source), \RuntimeException::class);
    $this->assertSame('sow', $this->cached('entity_test_rev', $source->id())->get('stage')->value);
    $this->assertSame(0, $this->rows('conversion_accounts'));
    $this->evidenceFails = FALSE;
    $this->assertSame('won', $this->convert($source)->get('stage')->value);
  }

  /**
   * A rejected root COMMIT leaves no win and permits a later valid conversion.
   */
  public function testConversionDeferredCommitFailureRecovers(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred constraints require PostgreSQL.');
    }
    $source = $this->source();
    $db->query('CREATE TABLE {conversion_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {conversion_evidence} ADD CONSTRAINT conversion_deferred FOREIGN KEY (record_id) REFERENCES {conversion_parent}(id) DEFERRABLE INITIALLY DEFERRED');
    $this->refused(fn() => $this->convert($source), \Exception::class);
    $this->assertSame('sow', $this->cached('entity_test_rev', $source->id())->get('stage')->value);
    $this->assertSame(0, $this->rows('conversion_accounts'));
    $db->query('ALTER TABLE {conversion_evidence} DROP CONSTRAINT conversion_deferred');
    $this->assertSame('won', $this->convert($source)->get('stage')->value);
  }

  /**
   * An independent row lock prevents context and account work from starting.
   */
  public function testConversionIndependentWriterExclusion(): void {
    $source = $this->source();
    $db = $this->container->get('database');
    Database::addConnectionInfo('conversion_locker', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'conversion_locker');
    $transaction = $other->startTransaction();
    $query = $other->select('entity_test_rev', 'r')->fields('r', ['id'])->condition('id', $source->id());
    $query->forUpdate();
    $query->execute()->fetchField();
    $pgsql = $db->driver() === 'pgsql';
    $db->query($pgsql ? "SET lock_timeout = '100ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    try {
      $this->refused(fn() => $this->convert($source), \Exception::class);
      $this->assertSame(0, $this->rows('conversion_accounts'));
    }
    finally {
      $transaction->rollBack();
      $db->query($pgsql ? 'SET lock_timeout = 0' : 'SET SESSION innodb_lock_wait_timeout = 50');
      Database::closeConnection('default', 'conversion_locker');
      Database::removeConnection('conversion_locker');
    }
    $this->assertSame('won', $this->convert($source)->get('stage')->value);
  }

  /**
   * A caller savepoint can undo a win even when its root later commits.
   */
  public function testConversionCallerSavepointRollback(): void {
    $contact = $this->contact();
    $source = $this->source([$contact]);
    $db = $this->container->get('database');
    $root = $db->startTransaction();
    $savepoint = $db->startTransaction('conversion_caller');
    $this->convert($source);
    $this->assertSame('won', $this->cached('entity_test_rev', $source->id())->get('stage')->value);
    $savepoint->rollBack();
    unset($savepoint);
    TransactionScope::commit($root);
    $this->assertSame('sow', $this->cached('entity_test_rev', $source->id())->get('stage')->value);
    $this->assertTrue($this->cached('entity_test', $contact->id())->get('client_user')->isEmpty());
    $this->assertSame(0, $this->rows('conversion_accounts'));
    $this->assertSame(0, $this->rows('conversion_evidence'));
  }

  /**
   * Creates a real contact.
   */
  private function contact(): EntityTest {
    $record = EntityTest::create(['name' => 'Synthetic contact']);
    $record->save();
    return $record;
  }

  /**
   * Creates a revisioned opportunity ready for conversion.
   */
  private function source(array $contacts = []): EntityTestRev {
    $record = EntityTestRev::create([
      'name' => 'Synthetic opportunity',
      'stage' => 'sow',
      'contact' => array_map(static fn($contact): array => ['target_id' => $contact->id()], $contacts),
    ]);
    $record->save();
    return $record;
  }

  /**
   * Returns unchanged storage for assertions.
   */
  private function fresh(string $type, int|string $id): ContentEntityInterface {
    $record = $this->container->get('entity_type.manager')->getStorage($type)->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Expected the synthetic content record.');
    }
    return $record;
  }

  /**
   * Reads through the entity cache after failure cleanup.
   */
  private function cached(string $type, int|string $id): ContentEntityInterface {
    $record = $this->container->get('entity_type.manager')->getStorage($type)->load($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Expected the synthetic content record.');
    }
    return $record;
  }

  /**
   * Replay authorizes the current locked record, not a stale caller snapshot.
   */
  public function testConversionAuthorizesLockedRecord(): void {
    $source = $this->source();
    $won = $this->convert($source);
    $restricted = $this->fresh('entity_test_rev', $source->id());
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $this->container->get('database')->update($table)->fields(['name' => 'Restricted current owner'])->condition('id', $restricted->id())->execute();
    }
    $seen = NULL;
    $writer = $this->writer(function (?ContentEntityInterface $record = NULL) use (&$seen): bool {
      $seen = $record;
      return $record === NULL || $record->label() !== 'Restricted current owner';
    });
    $this->refused(fn() => $writer->convert((int) $source->id(), (int) $source->getRevisionId(), (int) $this->client->id(), (int) $this->document->id(), 'synthetic-request'), AccessDeniedHttpException::class);
    $this->assertInstanceOf(ContentEntityInterface::class, $seen);
    $this->assertSame('Restricted current owner', $seen->label());
    $this->assertSame($won->getRevisionId(), $this->fresh('entity_test_rev', $source->id())->getRevisionId());
    $this->assertSame(1, $this->rows('conversion_accounts'));
    $this->assertSame(1, $this->rows('conversion_evidence'));
  }

  /**
   * Counts actual local rows.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * Requires a refusal of the expected family.
   */
  private function refused(callable $operation, string $class): \Throwable {
    try {
      $operation();
    }
    catch (\Throwable $error) {
      $this->assertInstanceOf($class, $error);
      return $error;
    }
    $this->fail('Conversion must refuse.');
  }

  /**
   * Invokes the original source revision with fixed synthetic context.
   */
  private function convert(EntityTestRev $source): ContentEntityInterface {
    return $this->writer()->convert((int) $source->id(), (int) $source->getRevisionId(), (int) $this->client->id(), (int) $this->document->id(), 'synthetic-request');
  }

  /**
   * Supplies current policy, actual account writes and guarded persistence.
   */
  private function writer(?\Closure $authorize = NULL): OpportunityConversion {
    $db = $this->container->get('database');
    return new OpportunityConversion($db, $this->container->get('entity_type.manager'), 'entity_test_rev', 'entity_test',
      $authorize ?? fn(): bool => $this->allowed,
      fn(int $client): bool => $this->eligible && $client === (int) $this->client->id(),
      function (int $client, int $document, string $request) use ($db): int {
        if (!$this->eligible || $client !== (int) $this->client->id() || $document !== (int) $this->document->id()) {
          throw new \InvalidArgumentException('Synthetic context is not qualified.');
        }
        $db->insert('conversion_accounts')->fields(['client_id' => $client, 'request_key' => $request])->execute();
        return (int) $this->document->getRevisionId();
      },
      function (ContentEntityInterface $record, string $reason) use ($db): void {
        if ($record->getEntityType()->isRevisionable()) {
          $record->setNewRevision(TRUE);
        }
        $record->save();
        $this->cached($record->getEntityTypeId(), $record->id());
        if ($this->evidenceFails) {
          throw new \RuntimeException('Required conversion evidence unavailable.');
        }
        $db->insert('conversion_evidence')->fields(['record_id' => $record->id()])->execute();
      });
  }

}
