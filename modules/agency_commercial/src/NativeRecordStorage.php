<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Exact storage and callback-free row verification for native contact roots.
 *
 * This helper grants no write permit or authorization. Domain commands retain
 * those checks and own their enclosing transaction and required evidence.
 */
final class NativeRecordStorage {

  /**
   * Constructs verification on the command's exact storage connection.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /**
   * Requires the allocator and every business row on this exact connection.
   */
  public function storage(string $type): SharedIdentityStorage {
    $storage = $this->entities->getStorage($type);
    if (!$storage instanceof SharedIdentityStorage || $storage->operationConnection() !== $this->database) {
      throw new \LogicException('contact_storage_unqualified');
    }
    return $storage;
  }

  /**
   * Field hooks can assign timestamps; allocation alone assigns numeric IDs.
   */
  public function businessValues(ContentEntityInterface $record): array {
    $values = [];
    foreach ($record->getFields(FALSE) as $name => $items) {
      if (in_array($name, ['id', 'revision_id', 'changed', 'revision_default'], TRUE)) {
        continue;
      }
      $definition = $items->getFieldDefinition()->getFieldStorageDefinition();
      if ($definition->isTranslatable() || $definition->getCardinality() === 0) {
        throw new \LogicException('contact_field_storage_unqualified');
      }
      if ($definition->getCardinality() !== 1) {
        $values[$name] = [];
        foreach ($items as $item) {
          if ($item->isEmpty()) {
            continue;
          }
          $properties = [];
          foreach ($definition->getColumns() as $property => $schema) {
            $properties[$property] = $this->columnValue($item->get($property)->getValue(), $schema);
          }
          $values[$name][] = $properties;
        }
        if ($definition->getCardinality() > 0 && count($values[$name]) > $definition->getCardinality()) {
          throw new \LogicException('contact_field_storage_unqualified');
        }
        continue;
      }
      $item = $items->isEmpty() ? [] : $items->first()->getValue();
      $values[$name] = [];
      foreach ($definition->getColumns() as $property => $schema) {
        $values[$name][$property] = $this->columnValue($item[$property] ?? NULL, $schema);
      }
    }
    return $values;
  }

  /**
   * Preserves text bytes while normalizing SQL integer hydration differences.
   */
  private function columnValue(mixed $value, array $schema): int|string|null {
    if (!empty($schema['serialize'])) {
      throw new \LogicException('contact_field_storage_unqualified');
    }
    if ($value === NULL) {
      return NULL;
    }
    return match ($schema['type']) {
      'int', 'serial' => (int) $value,
      'numeric' => $this->decimal($value, $schema),
      'varchar', 'varchar_ascii', 'char', 'text' => (string) $value,
      default => throw new \LogicException('contact_field_storage_unqualified'),
    };
  }

  /**
   * Canonicalizes exact decimal scale without floating-point arithmetic.
   */
  private function decimal(mixed $value, array $schema): string {
    $text = (string) $value;
    $scale = $schema['scale'] ?? NULL;
    $precision = $schema['precision'] ?? NULL;
    if (!is_int($scale) || !is_int($precision) || $scale < 0 || $precision < $scale
      || !preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D', $text, $parts)) {
      throw new \LogicException('commercial_decimal_unqualified');
    }
    $integer = ltrim($parts[2], '0');
    $fraction = rtrim($parts[3] ?? '', '0');
    if (strlen($fraction) > $scale || strlen($integer) > $precision - $scale) {
      throw new \LogicException('commercial_decimal_unqualified');
    }
    $negative = $parts[1] === '-' && ($integer !== '' || $fraction !== '');
    return ($negative ? '-' : '') . ($integer === '' ? '0' : $integer)
      . ($scale > 0 ? '.' . str_pad($fraction, $scale, '0') : '');
  }

  /**
   * Checks real base and selected revision rows without invoking load hooks.
   */
  public function assertPersisted(ContentEntityInterface $record, array $approved, SharedIdentityStorage $storage, bool $current = TRUE): void {
    $definition = $record->getEntityType();
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping) {
      throw new \LogicException('contact_field_storage_unqualified');
    }
    if (($current && !$record->isDefaultRevision()) || (int) $record->id() < 1 || (int) $record->getRevisionId() < 1) {
      throw new \LogicException('contact_storage_changed');
    }
    $tables = $current ? [$definition->getBaseTable(), $definition->getRevisionTable()] : [$definition->getRevisionTable()];
    foreach ($tables as $table) {
      if (!$table) {
        throw new \LogicException('contact_field_storage_unqualified');
      }
      $query = $this->database->select($table, 'c')->fields('c')
        ->condition('id', $record->id())->condition('revision_id', $record->getRevisionId());
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if (!$row || $current && isset($row['revision_default']) && (int) $row['revision_default'] !== 1) {
        throw new \LogicException('contact_storage_changed');
      }
      foreach ($mapping->getFieldNames($table) as $name) {
        if (!array_key_exists($name, $approved)) {
          continue;
        }
        $columns = $record->getFieldDefinition($name)->getFieldStorageDefinition()->getColumns();
        foreach ($mapping->getColumnNames($name) as $property => $column) {
          if (!array_key_exists($column, $row)
            || $this->columnValue($row[$column], $columns[$property]) !== $approved[$name][$property]) {
            throw new \LogicException('contact_storage_changed');
          }
        }
      }
    }
    foreach ($record->getFieldDefinitions() as $name => $field) {
      $definition = $field->getFieldStorageDefinition();
      if ($mapping->requiresDedicatedTableStorage($definition)) {
        if (!array_key_exists($name, $approved) || $definition->getCardinality() === 1) {
          throw new \LogicException('contact_field_storage_unqualified');
        }
        $this->assertDedicated($record, $definition, $approved[$name], $storage, $current);
      }
    }
  }

  /**
   * Verifies ordered compound/multivalue rows in current and revision tables.
   */
  private function assertDedicated(ContentEntityInterface $record, FieldStorageDefinitionInterface $definition, array $approved, SharedIdentityStorage $storage, bool $current): void {
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping) {
      throw new \LogicException('contact_field_storage_unqualified');
    }
    foreach ($current ? [FALSE, TRUE] : [TRUE] as $revision) {
      $table = $revision ? $mapping->getDedicatedRevisionTableName($definition) : $mapping->getDedicatedDataTableName($definition);
      $query = $this->database->select($table, 'f')->fields('f')
        ->condition('entity_id', $record->id())->condition('deleted', 0)->orderBy('delta')->orderBy('langcode');
      if ($revision) {
        $query->condition('revision_id', $record->getRevisionId());
      }
      $query->forUpdate();
      $rows = [];
      $result = $query->execute();
      while ($row = $result->fetchAssoc()) {
        $rows[] = $row;
      }
      if (count($rows) !== count($approved)) {
        throw new \LogicException('contact_storage_changed');
      }
      foreach ($rows as $delta => $row) {
        if ((int) $row['delta'] !== $delta || (int) $row['revision_id'] !== (int) $record->getRevisionId()
          || $row['bundle'] !== $record->bundle() || $row['langcode'] !== $record->getUntranslated()->language()->getId()) {
          throw new \LogicException('contact_storage_changed');
        }
        foreach ($definition->getColumns() as $property => $schema) {
          $column = $mapping->getFieldColumnName($definition, $property);
          if (!array_key_exists($column, $row) || $this->columnValue($row[$column], $schema) !== $approved[$delta][$property]) {
            throw new \LogicException('contact_storage_changed');
          }
        }
      }
    }
  }

  /**
   * Cleanup cannot turn a committed command into an apparent failed creation.
   */
  public function resetCache(SharedIdentityStorage $storage, ?array $ids = NULL): void {
    try {
      $storage->resetCache($ids);
    }
    catch (\Throwable) {
      // Do not print the record or exception, which can contain private data.
      try {
        error_log('Agency contact cache invalidation failed during transaction cleanup.');
      }
      catch (\Throwable) {
        // Reporting failure must not replace the original transaction result.
      }
    }
  }

}
