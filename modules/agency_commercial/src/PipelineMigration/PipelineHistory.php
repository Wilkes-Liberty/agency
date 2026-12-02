<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;

/**
 * Copies a complete preflighted population and verifies actual stored history.
 *
 * The target tables must be empty or an exact prior copy. Trusted guards must
 * qualify the complete source, tenant, actor and all-writer exclusion. Neither
 * a projection object nor possession of this helper grants migration authority.
 * No ordinary saves, source writes, authority changes or serial allocation
 * occur.
 *
 * @internal
 */
final class PipelineHistory {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly \Closure $assertCopy,
    private readonly \Closure $recordEvidence,
  ) {}

  /**
   * Reads a complete fenced population using retained structure, not values.
   *
   * The separate mandatory guard qualifies the retained lineage, actor, scope
   * and all-writer exclusion. The caller owns rollback on any callback failure.
   * Every stored row must round-trip through the registered field mapping.
   */
  public function read(PipelineProjection $mapping, \Closure $assertRead): PipelineProjection {
    $boundary = $this->boundary();
    $assertRead();
    $boundary();
    $tables = $this->plan($mapping, TRUE);
    $boundary();
    $stored = $this->stored($tables);
    $result = $this->readFields($mapping, $stored);
    $boundary();
    $result->inverse();
    $expected = $this->plan($result);
    $boundary();
    if (!$this->same($stored, $expected)) {
      throw new CommercialRefusal('pipeline_history_changed');
    }
    $assertRead();
    $boundary();
    if (!$this->same($this->stored($tables), $stored)) {
      throw new CommercialRefusal('pipeline_history_changed');
    }
    return $result;
  }

  /**
   * Returns an inverse-capable projection populated from actual stored fields.
   *
   * The enclosing copier retains source mappings and qualifies serials before
   * any normal target writer is enabled. Partial prior populations refuse.
   */
  public function restore(PipelineProjection $projection): PipelineProjection {
    $this->boundary();
    $manager = $this->database->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      throw new CommercialRefusal('pipeline_history_transaction_required');
    }
    $transaction = $this->database->startTransaction('agency_pipeline_copy_' . bin2hex(random_bytes(12)));
    $boundary = $this->boundary();
    $scope = array_keys(TransactionBoundary::stack($manager));
    try {
      ($this->assertCopy)($projection);
      $boundary();
      $expected = $this->plan($projection);
      $boundary();
      $actual = $this->stored($expected);
      $empty = array_filter($actual) === [];
      if (!$empty && !$this->same($actual, $expected)) {
        throw new CommercialRefusal('pipeline_history_conflict');
      }
      ($this->assertCopy)($projection);
      $boundary();
      if ($empty) {
        foreach ($expected as $table => $rows) {
          foreach ($rows as $row) {
            $this->database->insert($table)->fields($row)->execute();
          }
        }
        if (array_filter($expected) !== []) {
          ($this->recordEvidence)($projection);
          $boundary();
        }
      }
      ($this->assertCopy)($projection);
      $boundary();
      $stored = $this->stored($expected);
      if (!$this->same($stored, $expected)) {
        throw new CommercialRefusal('pipeline_history_changed');
      }
      $result = $this->readFields($projection, $stored);
      $boundary();
      if ($result->inverse() !== $projection->inverse()) {
        throw new CommercialRefusal('pipeline_history_changed');
      }
      foreach (['agency_opportunity', 'agency_activity'] as $type) {
        $this->storage($type)->resetCache();
      }
      $boundary();
      ($this->assertCopy)($projection);
      $boundary();
      if (!$this->same($this->stored($expected), $expected)) {
        throw new CommercialRefusal('pipeline_history_changed');
      }
      TransactionScope::commit($transaction);
      return $result;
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
      foreach (['agency_opportunity', 'agency_activity'] as $type) {
        try {
          $this->storage($type)->resetCache();
        }
        catch (\Throwable) {
          // Cache failure must not replace the original operation error.
        }
      }
      throw $error;
    }
  }

  /**
   * Builds the entire shared and dedicated table plan before any insert.
   */
  private function plan(PipelineProjection $projection, bool $structureOnly = FALSE): array {
    $tables = [];
    if (array_keys($projection->records()) !== ['agency_opportunity', 'agency_activity']) {
      throw new CommercialRefusal('pipeline_history_layout_unreviewed');
    }
    foreach ($projection->records() as $type => $roots) {
      $storage = $this->storage($type);
      $mapping = $storage->getTableMapping();
      $definition = $storage->getEntityType();
      if (!$mapping instanceof DefaultTableMapping || $definition->isTranslatable()) {
        throw new CommercialRefusal('pipeline_history_layout_unreviewed');
      }
      $base = $definition->getBaseTable();
      $history = $definition->getRevisionTable();
      $probe = $storage->create();
      if (!$probe instanceof ContentEntityInterface) {
        throw new CommercialRefusal('pipeline_history_layout_unreviewed');
      }
      $tables[$base] = $tables[$history] = [];
      $dedicated = [];
      foreach ($probe->getFieldDefinitions() as $name => $field) {
        $field = $field->getFieldStorageDefinition();
        if ($mapping->requiresDedicatedTableStorage($field)) {
          if (!$field->isRevisionable()) {
            throw new CommercialRefusal('pipeline_history_layout_unreviewed');
          }
          $currentTable = $mapping->getDedicatedDataTableName($field);
          $revisionTable = $mapping->getDedicatedRevisionTableName($field);
          if ($currentTable !== $type . '__' . $name || $revisionTable !== $type . '_revision__' . $name) {
            throw new CommercialRefusal('pipeline_history_layout_unreviewed');
          }
          $tables[$currentTable] = $tables[$revisionTable] = [];
          $dedicated[$name] = [$currentTable, $revisionTable];
        }
      }
      if (array_diff($mapping->getTableNames(), array_keys($tables)) !== []) {
        throw new CommercialRefusal('pipeline_history_layout_unreviewed');
      }
      if ($structureOnly) {
        continue;
      }
      foreach ($roots as $root) {
        $rows = [];
        foreach ($root['revisions'] as $revision) {
          $rows[] = [
            'revision_id' => $revision['revision_id'],
            'default' => $revision['default'],
            'langcode' => $revision['langcode'],
            'languages' => [$revision['langcode']],
            'fields' => array_map(static fn(array $items): array => [$revision['langcode'] => $items], $revision['fields']),
          ];
        }
        $snapshot = [
          'version' => 1,
          'source_type' => $type,
          'id' => $root['id'],
          'uuid' => $root['uuid'],
          'default_revision_id' => $root['default_revision_id'],
          'layout' => $root['native_layout'],
          'revision_count' => count($rows),
          'revisions' => $rows,
        ];
        foreach (RevisionHistorySnapshot::decode($snapshot, $storage) as $entity) {
          $tables[$history][] = $this->sharedRow($entity, $mapping, $history);
          if ($entity->isDefaultRevision()) {
            $tables[$base][] = $this->sharedRow($entity, $mapping, $base);
          }
          foreach ($dedicated as $name => [$currentTable, $revisionTable]) {
            foreach ($entity->get($name) as $delta => $item) {
              $row = [
                'bundle' => $entity->bundle(),
                'deleted' => 0,
                'entity_id' => (int) $entity->id(),
                'revision_id' => (int) $entity->getRevisionId(),
                'langcode' => $entity->language()->getId(),
                'delta' => $delta,
              ];
              foreach ($mapping->getColumnNames($name) as $property => $column) {
                $row[$column] = $item->get($property)->getValue();
              }
              $this->columns($mapping, $revisionTable, $row);
              $tables[$revisionTable][] = $row;
              if ($entity->isDefaultRevision()) {
                $this->columns($mapping, $currentTable, $row);
                $tables[$currentTable][] = $row;
              }
            }
          }
        }
      }
    }
    return $tables;
  }

  /**
   * Maps only the registered SQL properties of single-value shared fields.
   */
  private function sharedRow(ContentEntityInterface $entity, DefaultTableMapping $mapping, string $table): array {
    $row = [];
    foreach ($mapping->getFieldNames($table) as $name) {
      $items = $entity->get($name)->getValue();
      if (count($items) > 1) {
        throw new CommercialRefusal('pipeline_history_layout_unreviewed');
      }
      foreach ($mapping->getColumnNames($name) as $property => $column) {
        $value = $items[0][$property] ?? NULL;
        $row[$column] = is_bool($value) ? (int) $value : $value;
      }
    }
    $this->columns($mapping, $table, $row);
    return $row;
  }

  /**
   * Refuses columns with no explicit owner in the reviewed plan.
   */
  private function columns(DefaultTableMapping $mapping, string $table, array $row): void {
    if (array_diff($mapping->getAllColumns($table), array_keys($row)) !== []
      || array_diff(array_keys($row), $mapping->getAllColumns($table)) !== []) {
      throw new CommercialRefusal('pipeline_history_layout_unreviewed');
    }
  }

  /**
   * Reads the entire fenced target population using current locking reads.
   *
   * @phpstan-impure
   */
  private function stored(array $plan): array {
    $result = [];
    foreach ($plan as $table => $rows) {
      $query = $this->database->select($table, 'r')->fields('r');
      $query->forUpdate();
      $result[$table] = array_map(static fn(object $row): array => (array) $row, $query->execute()->fetchAll());
    }
    return $result;
  }

  /**
   * Compares every SQL byte, allowing only driver integer representation.
   */
  private function same(array $actual, array $expected): bool {
    foreach ($expected as $table => $rows) {
      if (count($actual[$table]) !== count($rows)) {
        return FALSE;
      }
      $canonical = static function (array $rows): array {
        $values = [];
        foreach ($rows as $row) {
          ksort($row);
          $row = array_map(static fn($value) => is_int($value) ? (string) $value : $value, $row);
          $values[] = json_encode($row, JSON_THROW_ON_ERROR);
        }
        sort($values, SORT_STRING);
        return $values;
      };
      if ($canonical($actual[$table]) !== $canonical($rows)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Hydrates typed fields from locked rows without using a stale SQL snapshot.
   */
  private function readFields(PipelineProjection $projection, array $stored): PipelineProjection {
    $fields = [];
    foreach ($projection->records() as $type => $roots) {
      $storage = $this->storage($type);
      $mapping = $storage->getTableMapping();
      if (!$mapping instanceof DefaultTableMapping) {
        throw new CommercialRefusal('pipeline_history_layout_unreviewed');
      }
      $definition = $storage->getEntityType();
      $base = $definition->getBaseTable();
      $history = $definition->getRevisionTable();
      $current = array_column($stored[$base], NULL, 'id');
      $revisions = array_column($stored[$history], NULL, 'revision_id');
      $probe = $storage->create();
      if (!$probe instanceof ContentEntityInterface) {
        throw new CommercialRefusal('pipeline_history_layout_unreviewed');
      }
      $fields[$type] = [];
      foreach ($roots as $uuid => $root) {
        $fields[$type][$uuid] = [];
        foreach ($root['revisions'] as $vid => $revision) {
          $baseRow = $current[$root['id']] ?? NULL;
          $revisionRow = $revisions[$vid] ?? NULL;
          if ($baseRow === NULL || $revisionRow === NULL) {
            throw new CommercialRefusal('pipeline_history_changed');
          }
          $row = array_replace($baseRow, $revisionRow);
          $values = [];
          foreach ($probe->getFieldDefinitions() as $name => $field) {
            if ($field->isComputed()) {
              continue;
            }
            $values[$name] = [];
            $field = $field->getFieldStorageDefinition();
            if ($mapping->requiresDedicatedTableStorage($field)) {
              $items = [];
              foreach ($stored[$mapping->getDedicatedRevisionTableName($field)] as $item) {
                if ((int) $item['entity_id'] === $root['id'] && (int) $item['revision_id'] === $vid) {
                  $items[(int) $item['delta']] = $item;
                }
              }
              ksort($items, SORT_NUMERIC);
              foreach ($items as $item) {
                $properties = [];
                foreach ($mapping->getColumnNames($name) as $property => $column) {
                  $properties[$property] = $item[$column];
                }
                $values[$name][] = $properties;
              }
            }
            else {
              foreach ($mapping->getColumnNames($name) as $property => $column) {
                $values[$name][0][$property] = $row[$column];
              }
            }
          }
          $record = $storage->create($values);
          if (!$record instanceof ContentEntityInterface) {
            throw new CommercialRefusal('pipeline_history_changed');
          }
          $record->enforceIsNew(FALSE);
          $record->setNewRevision(FALSE);
          $record->set('revision_id', $vid);
          $record->isDefaultRevision((int) $baseRow['revision_id'] === $vid);
          if ((int) $record->id() !== $root['id'] || $record->uuid() !== $uuid
            || $record->isDefaultRevision() !== $revision['default']) {
            throw new CommercialRefusal('pipeline_history_changed');
          }
          foreach (RevisionHistorySnapshot::fields($record) as $name => $translations) {
            if (array_keys($translations) !== [$revision['langcode']]) {
              throw new CommercialRefusal('pipeline_history_changed');
            }
            $fields[$type][$uuid][$vid][$name] = $translations[$revision['langcode']];
          }
        }
      }
    }
    return $projection->withStoredFields($fields);
  }

  /**
   * Only the two native handlers on this exact connection participate.
   */
  private function storage(string $type): IdentityPreservingStorage|SharedIdentityStorage {
    if (!in_array($type, ['agency_opportunity', 'agency_activity'], TRUE)) {
      throw new CommercialRefusal('pipeline_history_layout_unreviewed');
    }
    $storage = $this->entities->getStorage($type);
    if (!$storage instanceof IdentityPreservingStorage && !$storage instanceof SharedIdentityStorage) {
      throw new CommercialRefusal('pipeline_history_storage_unqualified');
    }
    $connection = $storage instanceof SharedIdentityStorage
      ? $storage->operationConnection() : $storage->storageConnection();
    if ($connection !== $this->database
      || $storage->getEntityTypeId() !== $type) {
      throw new CommercialRefusal('pipeline_history_storage_unqualified');
    }
    $definition = $storage->getEntityType();
    $class = $type === 'agency_opportunity' ? Opportunity::class : Activity::class;
    if ($definition->getClass() !== $class || !$definition->isRevisionable() || $definition->isTranslatable()
      || $definition->getBaseTable() !== $type || $definition->getRevisionTable() !== $type . '_revision') {
      throw new CommercialRefusal('pipeline_history_layout_unreviewed');
    }
    return $storage;
  }

  /**
   * Captures the exact enclosing transaction and native database connection.
   */
  private function boundary(): \Closure {
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO || !$client->inTransaction() || !$this->database->inTransaction()) {
      throw new CommercialRefusal('pipeline_history_transaction_required');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    return function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client->inTransaction() || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new CommercialRefusal('pipeline_history_transaction_changed');
      }
    };
  }

}
