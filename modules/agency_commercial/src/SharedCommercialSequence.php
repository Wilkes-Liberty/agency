<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_migrate\AuthorityRegister;
use Drupal\agency_migrate\Exception\MigrateRefusal;
use Drupal\agency_migrate\HostWriterFenceInterface;
use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;

/**
 * Inserts commercial IDs through one explicitly enrolled source/native stream.
 *
 * This optional composition requires agency_migrate. It installs no service,
 * grants no business authorization and accepts no request-supplied table map.
 * The caller owns its enclosing transaction and required evidence.
 * Every ordinary insertion in each listed table must use this namespace.
 */
final class SharedCommercialSequence {

  /**
   * Allocator on the exact insertion connection and complete table namespace.
   */
  private readonly SharedIdentityAllocator $allocator;

  /**
   * Constructs trusted table-to-owner/state rules for a single ID stream.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The exact connection used for insertion and reservation.
   * @param \Drupal\agency_migrate\AuthorityRegister $authority
   *   The authority register on that same connection.
   * @param \Drupal\agency_migrate\HostWriterFenceInterface $fence
   *   Complete host writer exclusion for the CRM domain.
   * @param \Drupal\Component\Uuid\UuidInterface $uuid
   *   Private allocation operation identity generator.
   * @param string $space
   *   Immutable shared ID namespace.
   * @param array<string, array{owner: string, states: list<string>}> $tables
   *   Every participating ID table, with its immutable owner and writer states.
   *   A target-only table can opt in to writing after removal.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly AuthorityRegister $authority,
    HostWriterFenceInterface $fence,
    private readonly UuidInterface $uuid,
    private readonly string $space,
    private readonly array $tables,
  ) {
    if (!self::identifier($space) || $tables === []) {
      throw new \InvalidArgumentException('Commercial sequence mapping is invalid.');
    }
    $owners = [];
    $terminalOwners = [];
    foreach ($tables as $table => $rule) {
      if (!self::identifier($table) || !is_array($rule) || count($rule) !== 2
        || !array_key_exists('owner', $rule) || !self::identifier($rule['owner'])
        || !array_key_exists('states', $rule) || !is_array($rule['states']) || $rule['states'] === []
        || array_diff($rule['states'], ['legacy', 'shadow', 'agency', 'removed']) !== []
        || in_array($rule['owner'], $owners, TRUE)) {
        throw new \InvalidArgumentException('Commercial sequence mapping is invalid.');
      }
      if (in_array('removed', $rule['states'], TRUE)) {
        if (!in_array('agency', $rule['states'], TRUE) || array_intersect($rule['states'], ['legacy', 'shadow']) !== []) {
          throw new \InvalidArgumentException('Only a target table can write after removal.');
        }
        $terminalOwners[] = $rule['owner'];
      }
      $owners[] = $rule['owner'];
    }
    $columns = array_fill_keys(array_keys($tables), 'id');
    // The shared allocator has two numeric kinds. This composition exposes
    // only ID insertion; no revision allocations exist for these tables.
    $this->allocator = new SharedIdentityAllocator($database, $authority, $fence, [
      $space => [
        'domain' => 'crm',
        'owners' => $owners,
        'id' => $columns,
        'revision' => $columns,
        'terminal_owners' => $terminalOwners,
      ],
    ]);
  }

  /**
   * Reserves and inserts one row inside the caller's unchanged scope.
   */
  public function insert(Connection $connection, string $table, array $values): int {
    if ($connection !== $this->database || !isset($this->tables[$table]) || array_key_exists('id', $values)) {
      throw new MigrateRefusal('commercial_sequence_mapping_invalid');
    }
    $assertBoundary = $this->boundary();
    $operation = $this->uuid->generate();
    $assertBoundary();
    $current = $this->authority->lockOperationAuthority($connection, 'crm');
    $rule = $this->tables[$table];
    if ($current === NULL || !in_array($current['state'], $rule['states'], TRUE)) {
      throw new MigrateRefusal('allocation_authority_changed');
    }
    // A private operation identity is rolled back with its row. Business
    // request receipts, not allocator operations, provide caller idempotency.
    // Like enrolled entity storage, this concrete wrapper always inserts the
    // business row in the same scope as its reservation, including savepoints.
    $id = $this->allocator->reserve('crm', $current['version'], $current['state'],
      $this->space, 'id', $rule['owner'], $operation, $operation, TRUE);
    $assertBoundary();
    $connection->insert($table)->fields(['id' => $id] + $values)->execute();
    return $id;
  }

  /**
   * Captures the caller's scope before any injected callback can replace it.
   */
  private function boundary(): \Closure {
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO
      || !$client->inTransaction() || !$this->database->inTransaction()
      || TransactionBoundary::stack($manager) === []) {
      throw new MigrateRefusal('writer_transaction_required');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    return function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client->inTransaction() || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new MigrateRefusal('commercial_sequence_transaction_changed');
      }
    };
  }

  /**
   * Accepts only trusted schema and namespace identifiers.
   */
  private static function identifier(mixed $value): bool {
    return is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $value) === 1;
  }

}
