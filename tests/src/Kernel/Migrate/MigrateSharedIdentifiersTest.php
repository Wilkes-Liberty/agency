<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\agency_migrate\UnavailableHostWriterFence;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared source/target allocation and rollback against installed SQL storage.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class MigrateSharedIdentifiersTest extends MigrateKernelTestBase {

  private const OWNER = '00000000-0000-4000-8000-000000000001';
  private const OTHER = '00000000-0000-4000-8000-000000000002';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $database = $this->container->get('database');
    foreach (['synthetic_source', 'synthetic_person', 'synthetic_organization'] as $table) {
      $database->schema()->createTable($table, [
        'fields' => ['id' => ['type' => 'int', 'not null' => TRUE], 'vid' => ['type' => 'int', 'not null' => TRUE]],
        'primary key' => ['id'],
      ]);
    }
    $this->container->get('agency_migrate.authority')->register('synthetic', 'Synthetic allocation qualification.');
  }

  /**
   * Every population contributes occupancy; IDs and VIDs remain separate.
   */
  public function testSharedAllocationRetryAndRollback(): void {
    $database = $this->container->get('database');
    foreach ([
      'synthetic_source' => [7, 70],
      'synthetic_person' => [9, 50],
      'synthetic_organization' => [4, 90],
    ] as $table => [$id, $vid]) {
      $database->insert($table)->fields(['id' => $id, 'vid' => $vid])->execute();
    }
    $allocator = $this->allocator();
    $transaction = $database->startTransaction();
    $this->assertSame(10, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'person', self::OWNER, 'new-person'));
    $this->assertSame(91, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'revision', 'person', self::OWNER, 'new-person-revision'));
    $database->insert('synthetic_person')->fields(['id' => 10, 'vid' => 91])->execute();
    TransactionBoundary::commit($transaction);
    $transaction = $database->startTransaction();
    $this->assertSame(10, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'person', self::OWNER, 'new-person'));
    $this->assertRefused(fn () => $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'organization', self::OTHER, 'new-person'), 'allocation_conflict');
    $this->assertSame(11, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'organization', self::OTHER, 'new-organization'));
    $this->assertSame(92, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'revision', 'organization', self::OTHER, 'organization-revision'));
    $database->insert('synthetic_organization')->fields(['id' => 11, 'vid' => 92])->execute();
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame(1, (int) $database->select('synthetic_organization', 'o')->countQuery()->execute()->fetchField());
    $this->assertSame(2, $this->rows('agency_migrate_identity_reservation'));
    $transaction = $database->startTransaction();
    $this->assertRefused(fn () => $this->allocator(FALSE, TRUE)->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'person', self::OWNER, 'new-person'), 'allocation_definition_changed');
    $transaction->rollBack();
    unset($transaction);
    // Deleting a record does not free the committed identities for reuse.
    $database->delete('synthetic_person')->condition('id', 10)->execute();
    $transaction = $database->startTransaction();
    $this->assertSame(11, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'organization', self::OTHER, 'new-organization'));
    $this->assertSame(92, $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'revision', 'person', self::OWNER, 'edited-person'));
    TransactionBoundary::commit($transaction);
    $this->assertNotEmpty($this->container->get('agency.recovery_uninstall_validator')->validate('agency_migrate'));
  }

  /**
   * Retirement preserves reservations for enrolled target owners.
   */
  public function testTerminalWriterKeepsReservations(): void {
    $database = $this->container->get('database');
    $authority = $this->container->get('agency_migrate.authority');
    $authority->transition('synthetic', 'shadow', 'Prepare synthetic handover.');
    $authority->transition('synthetic', 'agency', 'Complete synthetic handover.');
    $transaction = $database->startTransaction();
    $original = $this->allocator()->reserve('synthetic', 3, 'agency', 'contacts', 'id', 'person', self::OWNER, 'before-removal');
    TransactionBoundary::commit($transaction);

    $authority->transition('synthetic', 'removed', 'Complete synthetic retirement.');
    $transaction = $database->startTransaction();
    $allocator = $this->allocator(terminalOwners: ['person']);
    $this->assertSame($original, $allocator->reserve('synthetic', 4, 'removed', 'contacts', 'id', 'person', self::OWNER, 'before-removal'));
    $this->assertSame($original + 1, $allocator->reserve('synthetic', 4, 'removed', 'contacts', 'id', 'person', self::OWNER, 'after-removal'));
    $this->assertRefused(fn () => $allocator->reserve('synthetic', 4, 'removed', 'contacts', 'id', 'organization', self::OTHER, 'unenrolled'), 'allocation_unqualified');
    $this->assertRefused(fn () => $this->allocator()->reserve('synthetic', 4, 'removed', 'contacts', 'id', 'person', self::OWNER, 'default'), 'allocation_unqualified');
    TransactionBoundary::commit($transaction);
    $this->assertSame(2, $this->rows('agency_migrate_identity_reservation'));
  }

  /**
   * No implicit transaction, stale authority or incomplete exclusion can write.
   */
  public function testAllocationRequiresCurrentQualifiedBoundary(): void {
    $database = $this->container->get('database');
    $allocator = $this->allocator();
    $call = fn ($service, $generation = 1, $state = 'legacy', $space = 'contacts') => $service->reserve('synthetic', $generation, $state, $space, 'id', 'person', self::OWNER, 'boundary-check');
    $this->assertRefused(fn () => $call($allocator), 'writer_transaction_required');
    $transaction = $database->startTransaction();
    $this->assertRefused(fn () => $call($allocator, 2), 'allocation_authority_changed');
    $this->assertRefused(fn () => $call($allocator, 1, 'agency'), 'allocation_authority_changed');
    $this->assertRefused(fn () => $call($allocator, 1, 'legacy', 'unknown'), 'allocation_unqualified');
    $this->assertRefused(fn () => $call($this->allocator(TRUE)), 'writer_fence_unavailable');
    $transaction->rollBack();
    unset($transaction);
    $database->insert('synthetic_source')->fields(['id' => 2147483647, 'vid' => 1])->execute();
    $transaction = $database->startTransaction();
    $this->assertRefused(fn () => $call($allocator), 'allocation_exhausted');
    $transaction->rollBack();
    unset($transaction);
    $database->schema()->dropTable('synthetic_organization');
    $transaction = $database->startTransaction();
    $this->assertRefused(fn () => $call($allocator), 'allocation_unqualified');
    $this->assertSame(0, $this->rows('agency_migrate_identity_reservation'));
    $transaction->rollBack();
  }

  /**
   * A savepoint must not own a reservation, and serial counters move forward.
   */
  public function testRootScopeAndEnrolledSerialConsumption(): void {
    $database = $this->container->get('database');
    $database->schema()->createTable('synthetic_serial', [
      'fields' => [
        'id' => [
          'type' => 'serial',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'vid' => [
          'type' => 'int',
          'not null' => TRUE,
          'default' => 0,
        ],
      ],
      'primary key' => ['id'],
    ]);
    $allocator = $this->allocator(FALSE, FALSE, ['synthetic_serial' => 'id']);
    $root = $database->startTransaction();
    $savepoint = $database->startTransaction();
    $this->assertRefused(
      fn () => $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'person', self::OWNER, 'savepoint-check'),
      'writer_transaction_required',
    );
    $savepoint->rollBack();
    unset($savepoint);
    $this->assertSame(0, $this->rows('agency_migrate_identity_reservation'));
    $number = $allocator->reserve('synthetic', 1, 'legacy', 'contacts', 'id', 'person', self::OWNER, 'serial-check');
    TransactionBoundary::commit($root);
    unset($root);
    $this->assertSame(0, $this->rows('synthetic_serial'));
    $this->assertGreaterThan($number, $this->followingSerial('synthetic_serial'));
  }

  /**
   * Counts committed or pending rows on this test connection.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table, 'r')->countQuery()->execute()->fetchField();
  }

  /**
   * Observes the next native serial value.
   */
  private function followingSerial(string $table): int {
    $database = $this->container->get('database');
    $qualified = $database->prefixTables('{' . $table . '}');
    if ($database->driver() === 'pgsql') {
      $sequence = $database->query('SELECT pg_get_serial_sequence(:qualified, :column)', [
        ':qualified' => $qualified,
        ':column' => 'id',
      ])->fetchField();
      $last = $database->query(
        "SELECT last_value FROM pg_sequences WHERE schemaname = split_part(:sequence, '.', 1)"
        . " AND sequencename = split_part(:sequence, '.', 2)",
        [':sequence' => $sequence],
      )->fetchField();
      return (int) $last + 1;
    }
    // Observe the native allocator itself, not cached metadata.
    return (int) $database->insert($table)->fields(['vid' => 0])->execute();
  }

  /**
   * Trusted synthetic enrollment is not a production writer-fence claim.
   *
   * @param bool $unavailable
   *   TRUE when the refusing host fence must be used.
   * @param bool $changed
   *   TRUE when one enrolled population is omitted.
   * @param array<string, string> $extraIds
   *   Additional id table => column entries.
   * @param list<string> $terminalOwners
   *   Owners enrolled to continue reserving IDs after removal.
   */
  private function allocator(bool $unavailable = FALSE, bool $changed = FALSE, array $extraIds = [], array $terminalOwners = []): SharedIdentityAllocator {
    $columns = ['synthetic_source' => 'id', 'synthetic_person' => 'id', 'synthetic_organization' => 'id'] + $extraIds;
    if ($changed) {
      unset($columns['synthetic_organization']);
    }
    return new SharedIdentityAllocator(
      $this->container->get('database'),
      $this->container->get('agency_migrate.authority'),
      $unavailable ? new UnavailableHostWriterFence() : $this->container->get('agency_migrate.host_writer_fence'),
      [
        'contacts' => [
          'domain' => 'synthetic',
          'owners' => ['person', 'organization'],
          'terminal_owners' => $terminalOwners,
          'id' => $columns,
          'revision' => array_fill_keys(array_keys($columns), 'vid'),
        ],
      ],
    );
  }

}
