<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_migrate\Exception\MigrateRefusal;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Tests\agency\Fixtures\MigrateBatchSqlFault;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Failed batches cannot separate copies, progress and evidence intents.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class MigrateBatchAtomicityTest extends MigrateKernelTestBase {

  /**
   * A lost caller transaction cannot leave new autocommitted lineage behind.
   */
  public function testLostCallerTransactionCannotWriteReceipts(): void {
    $this->seedSources();
    $database = $this->container->get('database');
    $outer = $database->startTransaction('population_copy');
    $manager = $database->transactionManager();
    $this->assertInstanceOf(TransactionManagerBase::class, $manager);
    $scope = array_keys(TransactionBoundary::stack($manager));
    $this->container->set('agency_migrate_test.after_digest', static function () use ($outer, $manager, $scope): void {
      TransactionBoundary::rollbackScope($manager, $scope, $outer);
    });
    $reason = NULL;
    try {
      $this->copyAll();
    }
    catch (MigrateRefusal $error) {
      $reason = $error->reason;
    }
    finally {
      $this->container->set('agency_migrate_test.after_digest', NULL);
      unset($outer);
    }
    $this->assertFalse($database->inTransaction());
    foreach (['agency_migrate_lineage', 'agency_migrate_run', 'agency_migrate_outbox', 'agency_migrate_agency_item'] as $table) {
      $this->assertSame(0, (int) $database->select($table, 'r')->countQuery()->execute()->fetchField(), $table);
    }
    $this->assertSame('copy_transaction_lost', $reason);
  }

  /**
   * A callback cannot replace a scope by name or retain an extra savepoint.
   *
   * @dataProvider callbackScopeChanges
   */
  #[DataProvider('callbackScopeChanges')]
  public function testCallbackScopeChangeRollsBackBatch(bool $replace): void {
    $this->seedSources();
    $database = $this->container->get('database');
    $outer = $database->startTransaction('population_copy');
    $retained = NULL;
    $manager = $database->transactionManager();
    $this->assertInstanceOf(TransactionManagerBase::class, $manager);
    $this->container->set('agency_migrate_test.after_digest', static function () use ($database, $manager, $replace, &$retained): void {
      $stack = TransactionBoundary::stack($manager);
      $id = array_key_last($stack);
      $name = $replace ? $stack[$id]->name : 'retained_callback';
      if ($replace) {
        $manager->rollback($name, $id);
      }
      $retained = $database->startTransaction($name);
    });
    try {
      $this->assertRefused(fn () => $this->copyAll(), 'copy_transaction_lost');
    }
    finally {
      $this->container->set('agency_migrate_test.after_digest', NULL);
      unset($retained);
    }
    $this->assertCount(1, TransactionBoundary::stack($manager));
    foreach (['agency_migrate_lineage', 'agency_migrate_outbox', 'agency_migrate_agency_item'] as $table) {
      $this->assertSame(0, (int) $database->select($table, 'r')->countQuery()->execute()->fetchField(), $table);
    }
    $run = $database->select('agency_migrate_run', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertSame('failed', $run['status']);
    $this->assertSame('copy_transaction_lost', $run['error']);
    $outer->rollBack();
    $this->assertSame(0, (int) $database->select('agency_migrate_run', 'r')->countQuery()->execute()->fetchField());
  }

  /**
   * Both identity replacement and extra retained descendants are forbidden.
   */
  public static function callbackScopeChanges(): array {
    return ['replacement under the same name' => [TRUE], 'retained descendant' => [FALSE]];
  }

  /**
   * Inventory callbacks are protected before the first batch exists.
   */
  public function testInventoryCallbackCannotCommitDuringCleanup(): void {
    $this->seedSources();
    $database = $this->container->get('database');
    $retained = NULL;
    $this->container->set('agency_migrate_test.before_source_batch', static function () use ($database, &$retained): void {
      $retained = $database->startTransaction('retained_inventory');
      $database->update('agency_migrate_legacy_item_field_data')->fields(['title' => 'Unexpected mutation'])->condition('id', 1)->execute();
    });
    try {
      $this->assertRefused(fn () => $this->copyAll(), 'copy_transaction_lost');
    }
    finally {
      $this->container->set('agency_migrate_test.before_source_batch', NULL);
      unset($retained);
    }
    $this->assertFalse($database->inTransaction());
    $this->assertSame('Alpha', $this->source(1)->get('title')->value);
    $this->assertNull($this->target(1));
    $this->assertSame(0, (int) $database->select('agency_migrate_lineage', 'r')->countQuery()->execute()->fetchField());
  }

  /**
   * Real SQL failures preserve the prior batch and allow an exact resume.
   *
   * @dataProvider faultPoints
   */
  #[DataProvider('faultPoints')]
  public function testFailedBatchIsAtomic(string $point): void {
    $this->seedSources();
    $this->container->get('entity_type.manager')->getStorage('agency_migrate_legacy_item')->create([
      'title' => 'Delta',
      'payload' => 'body-d',
      'access_class' => 'open',
    ])->save();
    $database = $this->container->get('database');
    $fault = new MigrateBatchSqlFault($database, $point);
    $fault->install();
    try {
      $this->assertRefused(
        fn () => $this->container->get('agency_migrate.runner')->run('synthetic_item', 2, TRUE),
        'interrupted',
      );
      $this->assertFalse($database->inTransaction());
    }
    finally {
      $fault->remove();
    }
    $failed = $database->select('agency_migrate_run', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertSame('failed', $failed['status']);
    $this->assertSame('interrupted', $failed['error']);
    $this->assertSame(2, (int) $failed['cursor_source_id']);
    $this->assertSame(2, (int) $failed['copied']);
    $this->assertSame(0, (int) $failed['skipped']);
    $this->assertNotNull($this->target(1));
    $this->assertNotNull($this->target(2));
    $this->assertNull($this->target(3));
    $this->assertNull($this->target(4));
    $this->assertSame(2, (int) $database->select('agency_migrate_lineage', 'l')->countQuery()->execute()->fetchField());
    $this->assertSame([[1, 2, 2]], $this->windows($failed['run_id']));

    $receipt = $this->container->get('agency_migrate.runner')->resume($failed['run_id'], TRUE);
    $this->assertSame('completed', $receipt['status']);
    $this->assertSame(4, $receipt['cursor_source_id']);
    $this->assertSame(4, $receipt['copied']);
    $this->assertSame(0, $receipt['skipped']);
    $this->assertSame(4, (int) $database->select('agency_migrate_lineage', 'l')->countQuery()->execute()->fetchField());
    foreach ([1, 2, 3, 4] as $id) {
      $this->assertSame($this->source($id)->uuid(), $this->target($id)->uuid());
    }
    $this->assertSame([[1, 2, 2], [3, 4, 2]], $this->windows($failed['run_id']));
    $again = $this->container->get('agency_migrate.runner')->resume($failed['run_id'], TRUE);
    $this->assertSame($receipt, $again);
    $this->assertSame([[1, 2, 2], [3, 4, 2]], $this->windows($failed['run_id']));
  }

  /**
   * Boundaries after target copy, after cursor update and after intent insert.
   */
  public static function faultPoints(): array {
    return [
      'target before cursor' => ['target_before_cursor'],
      'cursor before outbox' => ['cursor_before_outbox'],
      'outbox insert failure' => ['outbox_failure'],
    ];
  }

  /**
   * Reads independently persisted, minimized intent windows.
   *
   * @return list<array{int, int, int}>
   *   Source range and copied count for each window.
   */
  private function windows(string $run_id): array {
    $result = $this->container->get('database')->select('agency_migrate_outbox', 'o')
      ->fields('o', ['metadata'])->condition('operation', 'lineage_batch')->execute();
    $windows = [];
    while ($row = $result->fetchAssoc()) {
      $metadata = json_decode($row['metadata'], TRUE, 512, JSON_THROW_ON_ERROR);
      if ($metadata['run_id'] === $run_id) {
        $windows[] = [$metadata['id_from'], $metadata['id_to'], $metadata['count']];
      }
    }
    sort($windows);
    return $windows;
  }

}
