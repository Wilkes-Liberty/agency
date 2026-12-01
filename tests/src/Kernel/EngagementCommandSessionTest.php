<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_engagement\TimeCommandSession;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Qualifies durable private-time command scope against actual storage.
 *
 * Failure modes: retry bypasses current authority; changed inputs or actors
 * collide; evidence/commit failures retain writes or receipts; cached revisions
 * escape rollback; a savepoint commits its parent; malformed scope reaches a
 * writer.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class EngagementCommandSessionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'entity_test', 'agency', 'agency_engagement'];

  /**
   * Synthetic current actor and independently withdrawn authority.
   */
  private int $actor = 7;
  /**
   * Current authorization supplied independently of stored receipts.
   */
  private bool $allowed = TRUE;
  /**
   * Inject a required evidence failure after an actual entity save.
   */
  private bool $evidenceFails = FALSE;
  /**
   * Observe serialization before current authorization.
   */
  private bool $locked = FALSE;
  /**
   * Observe cache invalidation after rollback.
   */
  private int $resets = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $schema = $this->container->get('database')->schema();
    $schema->createTable('time_receipts', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'actor' => ['type' => 'int', 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'retry_key' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'digest' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'result' => ['type' => 'text', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
      'unique keys' => ['scope' => ['actor', 'operation', 'retry_key']],
    ]);
    $schema->createTable('time_evidence', [
      'fields' => ['record_id' => ['type' => 'int', 'not null' => TRUE]],
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $database = $this->container->get('database');
    if ($database->driver() === 'pgsql' && $database->schema()->tableExists('time_evidence')) {
      $database->query('ALTER TABLE {time_evidence} DROP CONSTRAINT IF EXISTS time_evidence_record');
    }
    parent::tearDown();
  }

  /**
   * Retry is exact and scoped by operation, actor and the entire input.
   */
  public function testTimeSessionRetryScope(): void {
    $first = $this->executeCommand();
    self::assertSame($first, $this->executeCommand());
    self::assertSame(1, $this->storedCount('entity_test_rev'));
    self::assertSame(1, $this->storedCount('time_receipts'));
    try {
      $this->executeCommand(['seconds' => 8]);
      self::fail('Changed input reused a receipt.');
    }
    catch (ConflictHttpException $error) {
      self::assertStringContainsString('different input', $error->getMessage());
    }
    $this->actor = 8;
    self::assertNotSame($first['id'], $this->executeCommand()['id']);
    self::assertSame(2, $this->storedCount('time_receipts'));
    $other = $this->session()->run('entry_corrected', 'synthetic-retry', ['seconds' => 7], $this->authorize(), fn(): array => $this->write());
    self::assertNotSame($first['id'], $other['id']);
    self::assertSame(3, $this->storedCount('time_receipts'));
  }

  /**
   * A receipt is never an access grant after current authority is withdrawn.
   */
  public function testTimeSessionCurrentAuthorityBeforeRetry(): void {
    $this->executeCommand();
    $this->allowed = FALSE;
    try {
      $this->executeCommand();
      self::fail('Revoked authority read a retry result.');
    }
    catch (AccessDeniedHttpException) {
      self::assertSame(1, $this->storedCount('time_receipts'));
      self::assertSame(1, $this->storedCount('entity_test_rev'));
      self::assertSame(1, $this->resets);
    }
  }

  /**
   * Required evidence failures undo entity/revision and receipt creation.
   */
  public function testTimeSessionEvidenceRollback(): void {
    $this->evidenceFails = TRUE;
    try {
      $this->executeCommand();
      self::fail('Failed evidence was accepted.');
    }
    catch (\RuntimeException $error) {
      self::assertSame('Synthetic evidence failure.', $error->getMessage());
      self::assertSame(0, $this->storedCount('entity_test_rev'));
      self::assertSame(0, $this->storedCount('entity_test_rev_revision'));
      self::assertSame(0, $this->storedCount('time_receipts'));
      self::assertSame(0, $this->storedCount('time_evidence'));
      self::assertSame(1, $this->resets);
    }
    $this->evidenceFails = FALSE;
    $this->executeCommand();
    self::assertSame(1, $this->storedCount('time_receipts'));
    self::assertSame(1, $this->storedCount('time_evidence'));
  }

  /**
   * Releasing a savepoint never commits a caller-owned outer transaction.
   */
  public function testTimeSessionOuterRollback(): void {
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    $this->executeCommand();
    self::assertTrue($database->inTransaction());
    self::assertSame(1, $this->storedCount('time_receipts'));
    $outer->rollBack();
    self::assertSame(0, $this->storedCount('time_receipts'));
    self::assertSame(0, $this->storedCount('entity_test_rev'));
    self::assertSame(0, $this->storedCount('time_evidence'));
  }

  /**
   * Invalid bounded scope refuses before any mutation is attempted.
   */
  public function testTimeSessionInvalidScope(): void {
    foreach (['short', str_repeat('a', 129), 'invalid key'] as $key) {
      try {
        $this->executeCommand(key: $key);
        self::fail('Malformed retry key was accepted.');
      }
      catch (\InvalidArgumentException) {
        self::assertSame(0, $this->storedCount('entity_test_rev'));
      }
    }
    $this->actor = 0;
    $this->expectException(AccessDeniedHttpException::class);
    $this->executeCommand();
  }

  /**
   * A deferred root failure cannot expose a successful private command receipt.
   */
  public function testTimeSessionDeferredCommit(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'pgsql') {
      $this->markTestSkipped('PostgreSQL deferred constraints require PostgreSQL.');
    }
    $database->query('ALTER TABLE {time_evidence} ADD CONSTRAINT time_evidence_record FOREIGN KEY (record_id) REFERENCES {entity_test_rev} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->session()->run('entry_created', 'synthetic-retry', [], $this->authorize(), function () use ($database): array {
        $result = $this->write();
        $database->insert('time_evidence')->fields(['record_id' => 999999])->execute();
        return $result;
      });
      self::fail('Deferred failure returned a success receipt.');
    }
    catch (\Exception $error) {
      self::assertStringContainsString('time_evidence_record', $error->getMessage());
      self::assertSame(0, $this->storedCount('entity_test_rev'));
      self::assertSame(0, $this->storedCount('time_receipts'));
      self::assertSame(0, $this->storedCount('time_evidence'));
      self::assertSame(1, $this->resets);
    }
    $this->executeCommand();
    self::assertSame(1, $this->storedCount('time_receipts'));
  }

  /**
   * A committed receipt must preserve float types on exact replay.
   */
  public function testTimeSessionFloatReceiptReplay(): void {
    $session = $this->session();
    $mutation = function (): array {
      return $this->write() + ['hours' => 1.0];
    };
    $first = $session->run('entry_created', 'float-retry', [], $this->authorize(), $mutation);
    self::assertSame(1.0, $first['hours']);
    self::assertSame($first, $session->run('entry_created', 'float-retry', [], $this->authorize(), $mutation));
    self::assertSame(1, $this->storedCount('time_receipts'));
  }

  /**
   * Unsupported serialized results cannot commit an unreplayable command.
   */
  public function testTimeSessionUnsupportedReceiptRollback(): void {
    $deep = ['value' => 1];
    for ($level = 0; $level < 20; $level++) {
      $deep = ['nested' => $deep];
    }
    foreach ([$deep, ['object' => (object) ['value' => 1]]] as $receipt) {
      try {
        $this->session()->run('entry_created', 'invalid-receipt', [], $this->authorize(), function () use ($receipt): array {
          $this->write();
          return $receipt;
        });
        self::fail('An unreplayable receipt committed.');
      }
      catch (\JsonException | \UnexpectedValueException) {
        self::assertSame(0, $this->storedCount('entity_test_rev'));
        self::assertSame(0, $this->storedCount('time_receipts'));
        self::assertSame(0, $this->storedCount('time_evidence'));
      }
    }
    $this->executeCommand(key: 'invalid-receipt');
    self::assertSame(1, $this->storedCount('time_receipts'));
  }

  /**
   * Installs a scoped command over one explicitly mapped receipt store.
   */
  private function session(): TimeCommandSession {
    return new TimeCommandSession($this->container->get('database'), 'time_receipts', function (): void {
      self::assertTrue($this->container->get('database')->inTransaction());
      $this->locked = TRUE;
    }, function (): void {
      $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->resetCache();
      $this->resets++;
    });
  }

  /**
   * Checks independent current authorization under the installed lock.
   */
  private function authorize(): \Closure {
    return function (): int {
      self::assertTrue($this->locked);
      if (!$this->allowed) {
        throw new AccessDeniedHttpException();
      }
      return $this->actor;
    };
  }

  /**
   * Executes a command with an opaque key and stable normalized input.
   */
  private function executeCommand(array $input = ['seconds' => 7], string $key = 'synthetic-retry'): array {
    $this->locked = FALSE;
    return $this->session()->run('entry_created', $key, $input, $this->authorize(), fn(): array => $this->write());
  }

  /**
   * Saves an actual revision and its required local evidence together.
   */
  private function write(): array {
    $record = EntityTestRev::create(['name' => 'Synthetic private work']);
    $record->save();
    $this->container->get('database')->insert('time_evidence')->fields(['record_id' => $record->id()])->execute();
    if ($this->evidenceFails) {
      throw new \RuntimeException('Synthetic evidence failure.');
    }
    return ['id' => (int) $record->id(), 'revision' => (int) $record->getRevisionId()];
  }

  /**
   * Observes committed or in-flight storage without entity caches.
   */
  private function storedCount(string $table): int {
    return (int) $this->container->get('database')->select($table, 't')->countQuery()->execute()->fetchField();
  }

}
