<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Utility\UpdateException;

/**
 * Preserves phone history across string and Telephone storage upgrades.
 *
 * Conversion requires PostgreSQL transactional DDL and an exclusive table lock.
 * Installing current definitions and repeat no-op updates work on every driver.
 * The host owns module installation, provider names and the update-hook number.
 */
final class ContactFieldUpgrade {

  public function __construct(
    private readonly EntityDefinitionUpdateManagerInterface $definitions,
    private readonly EntityTypeManagerInterface $entities,
    private readonly Connection $database,
    private readonly EntityLastInstalledSchemaRepositoryInterface $installedSchema,
    private readonly StateInterface $state,
  ) {}

  /**
   * Installs absent phone/address fields or upgrades the reviewed phone type.
   *
   * @param string $entityTypeId
   *   The installed nontranslatable revisioned source entity type.
   * @param string $provider
   *   Its existing field provider; this operation transfers no ownership.
   * @param \Drupal\Core\Field\BaseFieldDefinition[] $fields
   *   The source entity's current field definitions.
   */
  public function apply(string $entityTypeId, string $provider, array $fields): void {
    $entityType = $this->definitions->getEntityType($entityTypeId);
    if ($entityType === NULL) {
      return;
    }
    $changes = [];
    foreach (['phone' => 'telephone', 'address' => 'address'] as $name => $type) {
      $definition = clone $fields[$name];
      if ($definition->getType() !== $type) {
        throw new UpdateException('Unreviewed contact target field type.');
      }
      $definition->setName($name)->setTargetEntityTypeId($entityTypeId)->setProvider($provider);
      $installed = $this->definitions->getFieldStorageDefinition($name, $entityTypeId);
      if ($installed !== NULL && $installed->getType() === $type) {
        if ($name === 'phone' && $this->needsPhoneUpgrade($installed, $definition)) {
          $changes[$name] = [$installed, $definition];
        }
        continue;
      }
      if ($installed !== NULL && ($name !== 'phone' || $installed->getType() !== 'string')) {
        throw new UpdateException('Unreviewed contact source field conversion.');
      }
      $changes[$name] = [$installed, $definition];
    }
    foreach ($changes as $name => [$installed, $definition]) {
      if ($installed === NULL) {
        $this->definitions->installFieldStorageDefinition($name, $entityTypeId, $provider, $definition);
      }
      else {
        $this->replacePhone($entityTypeId, $provider, $installed, $definition);
      }
    }
  }

  /**
   * Accepts only the shared layouts supplied by Telephone 1 and 2.
   */
  private function needsPhoneUpgrade(FieldStorageDefinitionInterface $installed, FieldStorageDefinitionInterface $definition): bool {
    $legacy = ['value' => ['type' => 'varchar', 'length' => 256]];
    $current = $legacy + ['e164' => ['type' => 'varchar', 'length' => 20, 'not null' => FALSE]];
    foreach ([$installed, $definition] as $field) {
      $schema = $field->getSchema();
      if (!$field->isBaseField() || $field->isTranslatable() || !$field->isRevisionable()
        || $field->getCardinality() !== 1 || $field->hasCustomStorage()
        || !in_array($schema['columns'], [$legacy, $current], TRUE)
        || $schema['indexes'] !== ($schema['columns'] === $legacy ? [] : ['e164' => ['e164']])
        || $schema['unique keys'] || $schema['foreign keys']) {
        throw new UpdateException('Unreviewed telephone storage definition.');
      }
    }
    $old = $installed->getColumns() === $legacy;
    if (!$old && $definition->getColumns() === $legacy) {
      throw new UpdateException('Telephone storage downgrade is not supported.');
    }
    // Refuse partial upgrades even when both plugin definitions appear current.
    $entityType = $this->entities->getDefinition($installed->getTargetEntityTypeId());
    foreach ([$entityType->getBaseTable(), $entityType->getRevisionTable()] as $table) {
      if (!$table || !$this->database->schema()->tableExists($table)
        || $this->database->schema()->fieldExists($table, 'phone') !== $old
        || $this->database->schema()->fieldExists($table, 'phone__value') === $old
        || $this->database->schema()->fieldExists($table, 'phone__e164') === $old) {
        throw new UpdateException('Telephone columns disagree with the installed definition.');
      }
      if ($this->database->driver() === 'pgsql') {
        $this->checkPhoneColumns($table, $old);
      }
    }
    return $old && $definition->getColumns() === $current;
  }

  /**
   * Refuses unexpected PostgreSQL types, defaults or partial conversions.
   */
  private function checkPhoneColumns(string $table, bool $legacy): void {
    $columns = $this->database->query(
      "SELECT attname, pg_catalog.format_type(atttypid, atttypmod)
       FROM pg_catalog.pg_attribute
       WHERE attrelid = :relation::regclass AND NOT attisdropped AND attnum > 0
       AND NOT attnotnull AND NOT atthasdef
       AND attname IN ('phone', 'phone__value', 'phone__e164')
       ORDER BY attname",
      [':relation' => $this->database->prefixTables('{' . $table . '}')],
    )->fetchAllKeyed();
    $expected = $legacy
      ? ['phone' => 'character varying(256)']
      : ['phone__e164' => 'character varying(20)', 'phone__value' => 'character varying(256)'];
    if ($columns !== $expected) {
      throw new UpdateException('Unexpected physical telephone column layout.');
    }
  }

  /**
   * Reads the exact bytes in stable entity and revision order.
   */
  private function snapshot(string $table, array $keys, string $column): array {
    $query = $this->database->select($table, 'c')->fields('c', $keys);
    $query->addField('c', $column, 'stored_phone');
    foreach ($keys as $key) {
      $query->orderBy($key);
    }
    return $query->execute()->fetchAll();
  }

  /**
   * Snapshots exact values under a writer lock and restores every revision.
   */
  private function replacePhone(string $entityTypeId, string $provider, FieldStorageDefinitionInterface $installed, FieldStorageDefinitionInterface $definition): void {
    if ($this->database->inTransaction()) {
      throw new UpdateException('Contact field conversion refuses an active transaction.');
    }
    $entityType = $this->entities->getDefinition($entityTypeId);
    $storage = $this->entities->getStorage($entityTypeId);
    if (!$storage instanceof SqlEntityStorageInterface || !$entityType->isRevisionable() || $entityType->isTranslatable()
      || $installed->getCardinality() !== 1 || !$installed->isRevisionable() || $installed->hasCustomStorage()) {
      throw new UpdateException('Unreviewed contact source storage layout.');
    }
    if ($this->database->driver() !== 'pgsql' || !$this->database->supportsTransactionalDDL()) {
      throw new UpdateException('Contact field conversion requires PostgreSQL transactional DDL.');
    }
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping || !$mapping->allowsSharedTableStorage($installed)) {
      throw new UpdateException('Contact field conversion requires shared base-field storage.');
    }
    $tables = [$entityType->getBaseTable(), $entityType->getRevisionTable()];
    $keys = [$entityType->getKey('id'), $entityType->getKey('revision')];
    $column = $mapping->getFieldColumnName($installed, 'value');
    $targetColumn = $mapping->getFieldColumnName($definition, 'value');
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]*$/D', $table)) {
        throw new UpdateException('Unreviewed contact source table.');
      }
      foreach (array_merge($keys, [$column]) as $field) {
        if (!$this->database->schema()->fieldExists($table, $field)) {
          throw new UpdateException('Missing contact history column.');
        }
      }
    }
    $transaction = $this->database->startTransaction();
    try {
      $snapshots = [];
      foreach ($tables as $table) {
        $this->database->query('LOCK TABLE {' . $table . '} IN ACCESS EXCLUSIVE MODE');
        if ($installed->getType() === 'telephone') {
          $this->checkPhoneColumns($table, TRUE);
        }
        $snapshots[$table] = $this->snapshot($table, $keys, $column);
      }
      if ($installed->getType() === 'telephone') {
        // Core changes columns only on empty fields. Preserve field identity
        // and avoid registering the old telephone as a deleted field.
        foreach ($tables as $table) {
          $this->database->update($table)->fields([$column => NULL])->isNotNull($column)->execute();
        }
        $this->definitions->updateFieldStorageDefinition($definition);
        $updated = $this->definitions->getFieldStorageDefinition('phone', $entityTypeId);
        if (!$updated || $updated->getType() !== 'telephone' || $this->needsPhoneUpgrade($updated, $definition)) {
          throw new UpdateException('Telephone storage update did not complete.');
        }
      }
      else {
        $this->definitions->uninstallFieldStorageDefinition($installed);
        $this->definitions->installFieldStorageDefinition('phone', $entityTypeId, $provider, $definition);
      }
      foreach ($snapshots as $table => $rows) {
        foreach ($rows as $row) {
          $update = $this->database->update($table)->fields([$targetColumn => $row->stored_phone]);
          foreach ($keys as $key) {
            $update->condition($key, $row->{$key});
          }
          if ($update->execute() !== 1) {
            throw new UpdateException('Contact history changed during field conversion.');
          }
        }
        $restored = $this->snapshot($table, $keys, $targetColumn);
        if (array_map('get_object_vars', $restored) !== array_map('get_object_vars', $rows)) {
          throw new UpdateException('Restored contact history differs from the source.');
        }
      }
      if (version_compare(\Drupal::VERSION, '11.3.0', '>=')) {
        $transaction->commitOrRelease();
      }
      else {
        // Retain the wrapper through legacy completion for failed-COMMIT
        // rollback and the original transaction's failure callbacks.
        $transaction->__destruct();
      }
      $transaction = NULL;
    }
    catch (\Throwable $error) {
      if ($transaction !== NULL) {
        $this->rollBack($transaction);
      }
      // Database rollback does not reset the repository's in-memory cache.
      $this->state->resetCache();
      $this->installedSchema->setLastInstalledFieldStorageDefinition($installed);
      $this->entities->clearCachedDefinitions();
      throw $error;
    }
  }

  /**
   * Preserves the original error and clears a rejected root COMMIT safely.
   */
  private function rollBack(Transaction $transaction): void {
    try {
      $transaction->rollBack();
      return;
    }
    catch (\Throwable) {
      // COMMIT may already have ended the native transaction.
    }
    try {
      $manager = $this->database->transactionManager();
      if (!$manager->has($transaction->name()) || !$manager->inTransaction()) {
        return;
      }
      $client = $this->database->getClientConnection();
      if ($client instanceof \PDO && !$client->inTransaction()) {
        $client->beginTransaction();
        $transaction->rollBack();
      }
    }
    catch (\Throwable) {
      // The conversion still fails with its original cause.
    }
  }

}
