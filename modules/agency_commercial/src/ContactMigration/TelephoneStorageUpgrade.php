<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\TypedData\TypedDataManagerInterface;
use Drupal\Core\Utility\UpdateException;

/**
 * Adds new telephone columns to an installed shared-table base field.
 *
 * Telephone 2.x adds a nullable "e164" column to its field type. Its own
 * post-update adds the column only to configurable fields, so a base field
 * built from ContactFieldDefinitions keeps an outdated installed definition.
 * Core refuses to change the schema of a field with data, so this adds the
 * missing nullable columns to the existing tables, records the current
 * definition and fills the new columns from the field type's own preSave().
 * Stored values are never rewritten.
 *
 * A host calls apply() from its own update hook for each entity type that
 * carries a telephone base field from ContactFieldDefinitions.
 */
final class TelephoneStorageUpgrade {

  /**
   * Rows filled per batch pass.
   */
  private const BATCH_SIZE = 200;

  public function __construct(
    private readonly EntityDefinitionUpdateManagerInterface $definitions,
    private readonly EntityTypeManagerInterface $entities,
    private readonly EntityFieldManagerInterface $fields,
    private readonly Connection $database,
    private readonly EntityLastInstalledSchemaRepositoryInterface $installedSchema,
    private readonly TypedDataManagerInterface $typedData,
  ) {}

  /**
   * Brings one installed telephone base field up to its current schema.
   *
   * @param string $entityTypeId
   *   The entity type that carries the field.
   * @param string $fieldName
   *   The telephone base field name.
   * @param array $sandbox
   *   The update hook's batch sandbox.
   *
   * @return string|null
   *   A summary once finished, otherwise NULL.
   */
  public function apply(string $entityTypeId, string $fieldName, array &$sandbox): ?string {
    if (!isset($sandbox['tables'])) {
      $added = $this->updateSchema($entityTypeId, $fieldName);
      if ($added === NULL) {
        $sandbox['#finished'] = 1;
        return sprintf('No telephone storage change for %s.%s.', $entityTypeId, $fieldName);
      }
      $sandbox['tables'] = $added;
      $sandbox['table'] = 0;
      $sandbox['last'] = NULL;
      $sandbox['filled'] = 0;
    }
    $this->fill($entityTypeId, $fieldName, $sandbox);
    if ($sandbox['#finished'] < 1) {
      return NULL;
    }
    return sprintf('Added telephone columns to %s.%s and filled %d rows.', $entityTypeId, $fieldName, $sandbox['filled']);
  }

  /**
   * Adds missing columns and records the current definition.
   *
   * @return array|null
   *   Per table: its key column and the added property columns, or NULL when
   *   the installed definition is already current.
   */
  private function updateSchema(string $entityTypeId, string $fieldName): ?array {
    $installed = $this->definitions->getFieldStorageDefinition($fieldName, $entityTypeId);
    $current = $this->fields->getFieldStorageDefinitions($entityTypeId)[$fieldName] ?? NULL;
    if ($installed === NULL || !$current instanceof BaseFieldDefinition
      || $installed->getType() !== 'telephone' || $current->getType() !== 'telephone') {
      return NULL;
    }
    $missing = array_diff_key($current->getColumns(), $installed->getColumns());
    if ($missing === []) {
      return NULL;
    }
    foreach ($missing as $property => $spec) {
      if (!empty($spec['not null'])) {
        throw new UpdateException(sprintf('Telephone column %s cannot be added to existing rows.', $property));
      }
    }
    $entityType = $this->entities->getDefinition($entityTypeId);
    $storage = $this->entities->getStorage($entityTypeId);
    if (!$entityType instanceof ContentEntityTypeInterface || !$storage instanceof SqlContentEntityStorage || $installed->getCardinality() !== 1 || $installed->hasCustomStorage()) {
      throw new UpdateException('Unreviewed telephone storage layout.');
    }
    $definitions = $this->fields->getFieldStorageDefinitions($entityTypeId);
    $mapping = $storage->getCustomTableMapping($entityType, $definitions);
    if (!$mapping instanceof DefaultTableMapping || !$mapping->allowsSharedTableStorage($current)) {
      throw new UpdateException('Telephone column upgrade requires shared base-field storage.');
    }
    $keys = [];
    foreach ([
      [$entityType->getBaseTable(), $entityType->getKey('id')],
      [$entityType->getDataTable(), $entityType->getKey('id')],
      [$entityType->getRevisionTable(), $entityType->getKey('revision')],
      [$entityType->getRevisionDataTable(), $entityType->getKey('revision')],
    ] as [$table, $key]) {
      if (is_string($table) && $table !== '' && is_string($key)) {
        $keys[$table] = $key;
      }
    }
    $schema = $this->database->schema();
    $tables = [];
    foreach ($mapping->getAllFieldTableNames($fieldName) as $table) {
      if (!isset($keys[$table])) {
        throw new UpdateException('Unreviewed telephone storage table.');
      }
      $columns = [];
      foreach ($missing as $property => $spec) {
        $column = $mapping->getFieldColumnName($current, $property);
        if (!$schema->fieldExists($table, $column)) {
          $schema->addField($table, $column, ['not null' => FALSE] + $spec);
        }
        $columns[$property] = $column;
      }
      $tables[] = [
        'table' => $table,
        'key' => $keys[$table],
        'value' => $mapping->getFieldColumnName($current, 'value'),
        'columns' => $columns,
      ];
    }
    // The columns exist now. Core adds the field's indexes and stores the
    // current definition; the flag only tells it the columns are handled.
    $handled = clone $current;
    $handled->setSetting('column_changes_handled', TRUE);
    $this->definitions->updateFieldStorageDefinition($handled);
    $this->installedSchema->setLastInstalledFieldStorageDefinition($current);
    $this->entities->clearCachedDefinitions();
    return $tables;
  }

  /**
   * Fills the added columns from the field type's own derivation.
   */
  private function fill(string $entityTypeId, string $fieldName, array &$sandbox): void {
    $tables = $sandbox['tables'];
    if ($sandbox['table'] >= count($tables)) {
      $sandbox['#finished'] = 1;
      return;
    }
    $target = $tables[$sandbox['table']];
    $definition = $this->fields->getFieldStorageDefinitions($entityTypeId)[$fieldName] ?? NULL;
    if (!$definition instanceof BaseFieldDefinition) {
      throw new UpdateException('Unreviewed telephone field definition.');
    }
    $query = $this->database->select($target['table'], 't')
      ->fields('t', [$target['key'], $target['value']])
      ->isNotNull('t.' . $target['value'])
      ->orderBy('t.' . $target['key'])
      ->range(0, self::BATCH_SIZE);
    if ($sandbox['last'] !== NULL) {
      $query->condition('t.' . $target['key'], $sandbox['last'], '>');
    }
    $rows = $query->execute()->fetchAllKeyed();
    if ($rows === []) {
      $sandbox['table']++;
      $sandbox['last'] = NULL;
      $sandbox['#finished'] = $sandbox['table'] >= count($tables) ? 1 : $sandbox['table'] / count($tables);
      return;
    }
    foreach ($rows as $id => $value) {
      $sandbox['last'] = $id;
      if ($value === '') {
        continue;
      }
      $list = $this->typedData->create($definition, [['value' => $value]]);
      if (!$list instanceof FieldItemListInterface) {
        throw new UpdateException('Unreviewed telephone field item list.');
      }
      $list->preSave();
      $item = $list->first();
      if ($item === NULL) {
        continue;
      }
      $fill = [];
      foreach ($target['columns'] as $property => $column) {
        $derived = $item->get($property)->getValue();
        if ($derived !== NULL && $derived !== '') {
          $fill[$column] = $derived;
        }
      }
      if ($fill !== []) {
        $this->database->update($target['table'])->fields($fill)->condition($target['key'], $id)->execute();
        $sandbox['filled']++;
      }
    }
    $sandbox['#finished'] = min(0.99, ($sandbox['table'] + 0.5) / count($tables));
  }

}
