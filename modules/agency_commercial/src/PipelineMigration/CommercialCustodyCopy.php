<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\agency_commercial\CommercialCustodySchema;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;

/**
 * Copies complete commercial state without executing or granting its work.
 *
 * Mandatory guards qualify complete source custody, current actor, authority,
 * all-writer exclusion and referenced identities. Shape checks do not establish
 * those facts. The caller reconciles this population with entity histories and
 * pins every participant through final commit. Native serial allocation must
 * be qualified separately before any ordinary writer is enabled.
 *
 * @internal
 */
final class CommercialCustodyCopy {

  public function __construct(
    private readonly Connection $database,
    private readonly \Closure $assertCopy,
    private readonly \Closure $recordEvidence,
  ) {}

  /**
   * Copies an empty target or verifies an exact complete prior copy.
   */
  public function restore(array $population): void {
    $this->boundary();
    $manager = $this->database->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      throw new CommercialRefusal('commercial_custody_transaction_required');
    }
    $transaction = $this->database->startTransaction('agency_commercial_custody_' . bin2hex(random_bytes(12)));
    $boundary = $this->boundary();
    $scope = array_keys(TransactionBoundary::stack($manager));
    try {
      ($this->assertCopy)($population);
      $boundary();
      $expected = self::normalize($population);
      $actual = $this->read();
      if (array_filter($actual) !== [] && $actual !== $expected) {
        throw new CommercialRefusal('commercial_custody_conflict');
      }
      if (array_filter($actual) === [] && array_filter($expected) !== []) {
        foreach ($expected as $table => $rows) {
          foreach ($rows as $row) {
            $this->database->insert($table)->fields($row)->execute();
          }
        }
        ($this->recordEvidence)($expected);
        $boundary();
      }
      ($this->assertCopy)($population);
      $boundary();
      if ($this->read() !== $expected) {
        throw new CommercialRefusal('commercial_custody_changed');
      }
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      try {
        if ($transaction !== NULL && $this->database->transactionManager() === $manager
          && TransactionBoundary::containsScope($scope, array_keys(TransactionBoundary::stack($manager)))) {
          TransactionBoundary::rollbackScope($manager, $scope, $transaction);
        }
      }
      catch (\Throwable) {
        TransactionScope::rollBack($this->database, $transaction);
      }
      throw $error;
    }
  }

  /**
   * Compares actual locked custody under a separate caller-owned read guard.
   *
   * Any callback failure requires the enclosing caller to roll back its root.
   */
  public function reconcile(array $population, \Closure $assertRead): void {
    $boundary = $this->boundary();
    $assertRead();
    $boundary();
    $expected = self::normalize($population);
    if ($this->read() !== $expected) {
      throw new CommercialRefusal('commercial_custody_changed');
    }
    $assertRead();
    $boundary();
    if ($this->read() !== $expected) {
      throw new CommercialRefusal('commercial_custody_changed');
    }
  }

  /**
   * Validates the closed storage shape without inventing or changing values.
   */
  public static function normalize(array $population): array {
    $schemas = CommercialCustodySchema::tables();
    if (array_diff_key($schemas, $population) !== [] || array_diff_key($population, $schemas) !== []) {
      throw new CommercialRefusal('commercial_custody_layout_invalid');
    }
    $result = [];
    foreach ($schemas as $table => $schema) {
      if (!is_array($population[$table])) {
        throw new CommercialRefusal('commercial_custody_layout_invalid');
      }
      $rows = $keys = [];
      foreach ($population[$table] as $row) {
        if (!is_array($row) || array_diff_key($row, $schema['fields']) !== []
          || array_diff_key($schema['fields'], $row) !== []) {
          throw new CommercialRefusal('commercial_custody_row_invalid');
        }
        $normalized = [];
        foreach ($schema['fields'] as $name => $field) {
          $value = $row[$name];
          if ($value === NULL) {
            if (!empty($field['not null'])) {
              throw new CommercialRefusal('commercial_custody_row_invalid');
            }
          }
          elseif (in_array($field['type'], ['int', 'serial'], TRUE)) {
            if (!(is_int($value) || is_string($value))
              || !preg_match('/^-?(0|[1-9][0-9]*)$/D', (string) $value)
              || (string) (int) $value !== (string) $value) {
              throw new CommercialRefusal('commercial_custody_row_invalid');
            }
            $value = (int) $value;
            if (($field['size'] ?? '') !== 'big' && ($value < -2147483648 || $value > 2147483647)
              || (!empty($field['unsigned']) && $value < 0)
              || ($field['type'] === 'serial' && $value < 1)) {
              throw new CommercialRefusal('commercial_custody_row_invalid');
            }
          }
          elseif (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || (isset($field['length']) && mb_strlen($value) > $field['length'])) {
            throw new CommercialRefusal('commercial_custody_row_invalid');
          }
          $normalized[$name] = $value;
        }
        foreach (['primary' => $schema['primary key']] + ($schema['unique keys'] ?? []) as $key => $columns) {
          $values = array_map(static fn(string $name): mixed => $normalized[$name], $columns);
          if ($key !== 'primary' && in_array(NULL, $values, TRUE)) {
            continue;
          }
          $identity = serialize($values);
          if (isset($keys[$key][$identity])) {
            throw new CommercialRefusal('commercial_custody_duplicate');
          }
          $keys[$key][$identity] = TRUE;
        }
        $rows[serialize(array_map(static fn(string $name): mixed => $normalized[$name], $schema['primary key']))] = $normalized;
      }
      ksort($rows, SORT_STRING);
      $result[$table] = array_values($rows);
    }
    return $result;
  }

  /**
   * Reads every native store with current locks, never a historical snapshot.
   */
  private function read(): array {
    $population = [];
    foreach (CommercialCustodySchema::tables() as $table => $schema) {
      $query = $this->database->select($table, 'r')->fields('r');
      $query->forUpdate();
      $population[$table] = array_map(static fn(object $row): array => (array) $row, $query->execute()->fetchAll());
    }
    return self::normalize($population);
  }

  /**
   * Captures the exact enclosing transaction and native database connection.
   */
  private function boundary(): \Closure {
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO || !$client->inTransaction() || !$this->database->inTransaction()) {
      throw new CommercialRefusal('commercial_custody_transaction_required');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    return function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client->inTransaction() || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new CommercialRefusal('commercial_custody_transaction_changed');
      }
    };
  }

}
