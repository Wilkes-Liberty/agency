<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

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
      if ($definition->getCardinality() !== 1) {
        throw new \LogicException('contact_field_storage_unqualified');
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
      'varchar', 'varchar_ascii', 'char', 'text' => (string) $value,
      default => throw new \LogicException('contact_field_storage_unqualified'),
    };
  }

  /**
   * Checks real base and selected revision rows without invoking load hooks.
   */
  public function assertPersisted(ContentEntityInterface $record, array $approved, SharedIdentityStorage $storage): void {
    $definition = $record->getEntityType();
    $mapping = $storage->getTableMapping();
    if (!$record->isDefaultRevision() || (int) $record->id() < 1 || (int) $record->getRevisionId() < 1) {
      throw new \LogicException('contact_storage_changed');
    }
    foreach ([$definition->getBaseTable(), $definition->getRevisionTable()] as $table) {
      if (!$table) {
        throw new \LogicException('contact_field_storage_unqualified');
      }
      $query = $this->database->select($table, 'c')->fields('c')
        ->condition('id', $record->id())->condition('revision_id', $record->getRevisionId());
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if (!$row || isset($row['revision_default']) && (int) $row['revision_default'] !== 1) {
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
