<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Utility\UpdateException;

/**
 * Widens activity text and epoch storage without rewriting historical values.
 *
 * Completed schema changes are retryable. Recovery from an interruption inside
 * an individual database-driver schema operation is not claimed.
 */
final class ActivityCapacityUpgrade {

  public function __construct(
    private readonly EntityDefinitionUpdateManagerInterface $updates,
    private readonly EntityTypeManagerInterface $entities,
    private readonly EntityFieldManagerInterface $fields,
    private readonly Connection $database,
  ) {}

  /**
   * Preflights both fields before widening their current and revision columns.
   */
  public function apply(): void {
    $type = 'agency_activity';
    $installed = $this->updates->getEntityType($type);
    if ($installed === NULL) {
      return;
    }
    $current = $this->entities->getDefinition($type);
    $storage = $this->entities->getStorage($type);
    if (PHP_INT_SIZE < 8 || !$installed instanceof ContentEntityTypeInterface
      || !$current instanceof ContentEntityTypeInterface || !$storage instanceof IdentityPreservingStorage
      || $installed->getClass() !== Activity::class || $current->getClass() !== Activity::class
      || !$installed->isRevisionable() || !$current->isRevisionable()
      || $installed->isTranslatable() || $current->isTranslatable()
      || $installed->getKeys() !== $current->getKeys()
      || $installed->getStorageClass() !== IdentityPreservingStorage::class
      || $current->getStorageClass() !== IdentityPreservingStorage::class
      || $installed->getBaseTable() !== $type || $current->getBaseTable() !== $type
      || $installed->getRevisionTable() !== $type . '_revision' || $current->getRevisionTable() !== $type . '_revision') {
      throw new UpdateException('Unreviewed activity capacity layout or unsupported integer precision.');
    }
    $expected = Activity::baseFieldDefinitions($current);
    $runtime = $this->fields->getFieldStorageDefinitions($type);
    $previous = [
      'summary' => BaseFieldDefinition::create('string')->setSetting('max_length', 255)->setRevisionable(TRUE),
      'occurred_at' => BaseFieldDefinition::create('timestamp')->setRevisionable(TRUE),
    ];
    $mapping = $storage->getTableMapping();
    $schema = $this->database->schema();
    $plans = [];
    foreach ($previous as $name => $old) {
      $field = $this->updates->getFieldStorageDefinition($name, $type);
      $target = $expected[$name]->getFieldStorageDefinition();
      if (!isset($runtime[$name]) || !$runtime[$name] instanceof BaseFieldDefinition || !$this->matches($runtime[$name], $target)
        || $field === NULL || (!$this->matches($field, $old) && !$this->matches($field, $target))) {
        throw new UpdateException('Unreviewed activity capacity field: ' . $name);
      }
      $columns = $mapping->getColumnNames($name);
      if ($columns !== ['value' => $name]) {
        throw new UpdateException('Unreviewed activity capacity column mapping.');
      }
      foreach ([$type, $type . '_revision'] as $table) {
        if (!in_array($name, $mapping->getFieldNames($table), TRUE) || !$schema->fieldExists($table, $name)) {
          throw new UpdateException('Missing activity capacity column.');
        }
      }
      // A fully recorded completed update needs no further DDL. A temporary
      // handled marker means metadata cleanup is still outstanding.
      if (!$this->matches($field, $target) || array_key_exists('column_changes_handled', $field->getSettings())) {
        $plans[$name] = $runtime[$name];
      }
    }
    foreach ($plans as $name => $field) {
      $column = $field->getSchema()['columns']['value'] + ['not null' => FALSE];
      foreach ([$type, $type . '_revision'] as $table) {
        $schema->changeField($table, $name, $name, $column);
      }
      // Core refuses populated column changes unless their caller has handled
      // them. Record that only after both schema operations returned normally.
      $handled = clone $field;
      $handled->setSetting('column_changes_handled', TRUE);
      $this->updates->updateFieldStorageDefinition($handled);
      // Use the untouched definition: setSettings() does not remove old keys.
      $this->updates->updateFieldStorageDefinition($field);
    }
  }

  /**
   * Accepts only reviewed storage shapes and a completed-operation marker.
   */
  private function matches(FieldStorageDefinitionInterface $actual, FieldStorageDefinitionInterface $expected): bool {
    $settings = $actual->getSettings();
    if (array_key_exists('column_changes_handled', $settings)) {
      if ($settings['column_changes_handled'] !== TRUE) {
        return FALSE;
      }
      unset($settings['column_changes_handled']);
    }
    return $actual instanceof FieldDefinitionInterface
      && $actual->getProvider() === 'agency_commercial'
      && $actual->getType() === $expected->getType()
      && $settings === $expected->getSettings()
      && $actual->getCardinality() === 1 && $actual->isRevisionable()
      && !$actual->isTranslatable() && !$actual->hasCustomStorage() && !$actual->isComputed();
  }

}
