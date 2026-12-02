<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;

/**
 * Retains selected conversion-provider rows without invoking load callbacks.
 */
final class ConversionSubjectProof {

  /**
   * Constructs a private snapshot of trusted provider queries.
   */
  private function __construct(
    private readonly Connection $database,
    private readonly array $queries,
    private readonly array $rows,
  ) {}

  /**
   * Captures explicit provider predicates inside the caller transaction.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The caller's transaction connection.
   * @param list<array{0: string, 1: array<string, int|string>, 2?: list<string>}> $queries
   *   Trusted tables, predicates and optional columns, never request SQL.
   */
  public static function capture(Connection $database, array $queries): self {
    $rows = [];
    foreach ($queries as $query) {
      $rows[] = self::read($database, $query[0], $query[1], $query[2] ?? NULL);
    }
    return new self($database, $queries, $rows);
  }

  /**
   * Captures current and selected history rows before entity hydration.
   */
  public static function entity(Connection $database, EntityTypeManagerInterface $entities, string $type, int $id, ?int $revision): self {
    $definition = $entities->getDefinition($type);
    $storage = $entities->getStorage($type);
    if (!$storage instanceof SqlEntityStorageInterface || !$storage->getTableMapping() instanceof DefaultTableMapping) {
      throw new \LogicException('conversion_proof_storage_unqualified');
    }
    $mapping = $storage->getTableMapping();
    $shared = array_filter([
      $definition->getBaseTable(), $definition->getDataTable(),
      $definition->getRevisionTable(), $definition->getRevisionDataTable(),
    ]);
    $history = array_filter([$definition->getRevisionTable(), $definition->getRevisionDataTable()]);
    $queries = [];
    foreach ($mapping->getTableNames() as $table) {
      if (in_array($table, $shared, TRUE)) {
        $idColumn = array_values($mapping->getColumnNames($definition->getKey('id')))[0];
        $conditions = [$idColumn => $id];
        if (in_array($table, $history, TRUE)) {
          if ($revision === NULL) {
            throw new \LogicException('conversion_proof_revision_unavailable');
          }
          $revisionColumn = array_values($mapping->getColumnNames($definition->getKey('revision')))[0];
          $conditions[$revisionColumn] = $revision;
        }
      }
      else {
        if (!in_array('entity_id', $mapping->getAllColumns($table), TRUE)) {
          throw new \LogicException('conversion_proof_storage_unqualified');
        }
        $conditions = ['entity_id' => $id];
        $fields = $mapping->getFieldNames($table);
        $current = $fields !== [] && $mapping->getFieldTableName(reset($fields)) === $table;
        if ($revision !== NULL && !$current) {
          $conditions['revision_id'] = $revision;
        }
      }
      $queries[] = [$table, $conditions];
    }
    return self::capture($database, $queries);
  }

  /**
   * Verifies captured rows with SQL only, after every business callback.
   */
  public function verify(): void {
    foreach ($this->queries as $index => $query) {
      if (self::read($this->database, $query[0], $query[1], $query[2] ?? NULL) !== $this->rows[$index]) {
        throw new \LogicException('conversion_provider_predicates_changed');
      }
    }
  }

  /**
   * Reads deterministic current rows under the existing transaction.
   */
  private static function read(Connection $database, string $table, array $conditions, ?array $columns = NULL): array {
    if (!$database->inTransaction()) {
      throw new \LogicException('conversion_proof_transaction_required');
    }
    $query = $database->select($table, 'p')->fields('p', $columns ?? []);
    foreach ($conditions as $column => $value) {
      $query->condition($column, $value);
    }
    $query->forUpdate();
    $result = $query->execute();
    $rows = [];
    while ($row = $result->fetchAssoc()) {
      ksort($row, SORT_STRING);
      $rows[] = $row;
    }
    usort($rows, static fn(array $a, array $b): int => strcmp(serialize($a), serialize($b)));
    return $rows;
  }

}
