<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Utility\UpdateException;

/**
 * Preserves phone history across string and Telephone storage upgrades.
 *
 * Every driver renames the stored column in place, adds the nullable E.164
 * column and records the new definition, so memory and time do not grow with
 * the number of stored values. PostgreSQL does this inside one transaction
 * under exclusive table locks. Other drivers cannot roll back DDL, so every
 * step checks the physical state first and an interrupted run resumes. Stored
 * values are hashed page by page before and after on every driver. The host
 * owns module installation, provider names and the update-hook number.
 */
final class ContactFieldUpgrade {

  /**
   * Rows hashed per page when comparing stored values.
   */
  private const PAGE = 1000;

  /**
   * The single phone column of a string or Telephone 1 field.
   */
  private const LEGACY = ['value' => ['type' => 'varchar', 'length' => 256]];

  /**
   * The Telephone 2 columns Agency stores and reads.
   */
  private const OWNED = self::LEGACY + ['e164' => ['type' => 'varchar', 'length' => 20, 'not null' => FALSE]];

  public function __construct(
    private readonly EntityDefinitionUpdateManagerInterface $definitions,
    private readonly EntityTypeManagerInterface $entities,
    private readonly Connection $database,
    private readonly EntityLastInstalledSchemaRepositoryInterface $installedSchema,
    private readonly StateInterface $state,
    private ?EntityFieldManagerInterface $fields = NULL,
  ) {
    // Host update hooks written before the field manager was added still work.
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    $this->fields ??= \Drupal::service('entity_field.manager');
  }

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
      if ($installed !== NULL) {
        $this->checkTelephoneLayout('new', $definition);
        if ($definition->getColumns() === self::LEGACY) {
          throw new UpdateException('Unreviewed telephone storage definition: the new phone field has no E.164 column.');
        }
      }
      $changes[$name] = [$installed, $definition];
    }
    foreach ($changes as $name => [$installed, $definition]) {
      if ($installed === NULL) {
        $this->definitions->installFieldStorageDefinition($name, $entityTypeId, $provider, $definition);
      }
      else {
        $this->replacePhone($entityTypeId, $installed, $definition);
      }
    }
  }

  /**
   * Accepts the Telephone 1 layout and Telephone 2 layouts Agency can store.
   *
   * Agency owns the value and E.164 columns and their index. A later
   * Telephone 2 release may add nullable columns; they are added beside the
   * stored data. Any other change is refused with the reason.
   */
  private function needsPhoneUpgrade(FieldStorageDefinitionInterface $installed, FieldStorageDefinitionInterface $definition): bool {
    foreach (['installed' => $installed, 'new' => $definition] as $role => $field) {
      $this->checkTelephoneLayout($role, $field);
    }
    $old = $installed->getColumns() === self::LEGACY;
    if (!$old && $definition->getColumns() === self::LEGACY) {
      throw new UpdateException('Telephone storage downgrade is not supported.');
    }
    if ($definition->getColumns() === self::LEGACY) {
      throw new UpdateException('Unreviewed telephone storage definition: the new phone field has no E.164 column. Install Telephone 2 before running the updates.');
    }
    // Columns both definitions share must keep their specification; only new
    // nullable columns and their indexes may be added.
    foreach (array_intersect_key($installed->getColumns(), $definition->getColumns()) as $name => $spec) {
      if ($definition->getColumns()[$name] !== $spec) {
        throw new UpdateException(sprintf('Unreviewed telephone storage definition: the new phone field changes the stored %s column.', $name));
      }
    }
    $installedIndexes = $installed->getSchema()['indexes'];
    foreach ($installedIndexes as $name => $columns) {
      if (($definition->getSchema()['indexes'][$name] ?? NULL) !== $columns) {
        throw new UpdateException(sprintf('Unreviewed telephone storage definition: the new phone field changes or removes the %s index.', $name));
      }
    }
    $removed = array_diff_key($installed->getColumns(), $definition->getColumns());
    if ($removed !== []) {
      throw new UpdateException(sprintf('The new Telephone storage removes the stored column(s) %s. Agency does not drop stored phone data.', implode(', ', array_keys($removed))));
    }
    $added = array_diff_key($definition->getColumns(), $installed->getColumns());
    // Refuse partial upgrades even when both plugin definitions appear current.
    // An interrupted conversion on a database without transactional DDL may
    // leave a table renamed; only that resumable state is accepted besides
    // the two layouts.
    $resumable = $old && !$this->transactionalDdl();
    $entityType = $this->entities->getDefinition($installed->getTargetEntityTypeId());
    foreach ([$entityType->getBaseTable(), $entityType->getRevisionTable()] as $table) {
      if (!$table || !$this->database->schema()->tableExists($table)) {
        throw new UpdateException('Telephone columns disagree with the installed definition.');
      }
      if ($resumable && $this->phoneState($table, 'phone', 'phone__value', 'phone__e164') !== 'mixed') {
        continue;
      }
      if ($this->database->schema()->fieldExists($table, 'phone') !== $old
        || $this->database->schema()->fieldExists($table, 'phone__value') === $old
        || $this->database->schema()->fieldExists($table, 'phone__e164') === $old) {
        throw new UpdateException('Telephone columns disagree with the installed definition.');
      }
      if ($this->database->driver() === 'pgsql') {
        $this->checkPhoneColumns($table, $old);
      }
    }
    return $old || $added !== [];
  }

  /**
   * Refuses a telephone storage definition Agency has not reviewed.
   *
   * @param string $role
   *   Which definition is checked, for the message: installed or new.
   * @param \Drupal\Core\Field\FieldStorageDefinitionInterface $field
   *   The definition.
   */
  private function checkTelephoneLayout(string $role, FieldStorageDefinitionInterface $field): void {
    if (!$field->isBaseField() || $field->isTranslatable() || !$field->isRevisionable()
      || $field->getCardinality() !== 1 || $field->hasCustomStorage()) {
      throw new UpdateException(sprintf('Unreviewed telephone storage definition: the %s phone field must be a single, revisionable, untranslatable base field.', $role));
    }
    $schema = $field->getSchema();
    if ($schema['unique keys'] || $schema['foreign keys']) {
      throw new UpdateException(sprintf('Unreviewed telephone storage definition: the %s phone field declares unique or foreign keys.', $role));
    }
    $columns = $schema['columns'];
    if ($columns === self::LEGACY) {
      if ($schema['indexes'] !== []) {
        throw new UpdateException(sprintf('Unreviewed telephone storage definition: the %s single-column phone field declares indexes.', $role));
      }
      return;
    }
    foreach (self::OWNED as $name => $spec) {
      if (($columns[$name] ?? NULL) !== $spec) {
        throw new UpdateException(sprintf('Unreviewed telephone storage definition: the %s phone field changes the Agency-owned %s column.', $role, $name));
      }
    }
    if (($schema['indexes']['e164'] ?? NULL) !== ['e164']) {
      throw new UpdateException(sprintf('Unreviewed telephone storage definition: the %s phone field has no E.164 index.', $role));
    }
    foreach (array_diff_key($columns, self::OWNED) as $name => $spec) {
      if (!empty($spec['not null'])) {
        throw new UpdateException(sprintf('Unreviewed telephone storage definition: the %s phone field adds the required column %s, which existing contact rows cannot fill.', $role, $name));
      }
    }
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
   * Converts the stored phone column without copying any value.
   *
   * Every driver renames the stored column in place and adds the missing
   * columns and index. PostgreSQL does this inside one transaction under
   * exclusive locks on both tables, so a failure leaves nothing changed.
   * Other drivers cannot roll back DDL; each step checks the physical state
   * first, so an interrupted run resumes.
   */
  private function replacePhone(string $entityTypeId, FieldStorageDefinitionInterface $installed, FieldStorageDefinitionInterface $definition): void {
    if ($this->database->inTransaction()) {
      throw new UpdateException('Contact field conversion refuses an active transaction.');
    }
    $entityType = $this->entities->getDefinition($entityTypeId);
    $storage = $this->entities->getStorage($entityTypeId);
    if (!$storage instanceof SqlEntityStorageInterface || !$entityType->isRevisionable() || $entityType->isTranslatable()
      || $installed->getCardinality() !== 1 || !$installed->isRevisionable() || $installed->hasCustomStorage()) {
      throw new UpdateException('Unreviewed contact source storage layout.');
    }
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping || !$mapping->allowsSharedTableStorage($installed)) {
      throw new UpdateException('Contact field conversion requires shared base-field storage.');
    }
    $tables = [$entityType->getBaseTable(), $entityType->getRevisionTable()];
    $keys = [$entityType->getKey('id'), $entityType->getKey('revision')];
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]*$/D', $table)) {
        throw new UpdateException('Unreviewed contact source table.');
      }
    }
    if (!$this->transactionalDdl()) {
      $this->convertInPlace($entityTypeId, $tables, $keys, $installed, $definition, $mapping);
      return;
    }
    $transaction = $this->database->startTransaction();
    try {
      foreach ($tables as $table) {
        // Writers wait until the conversion commits or rolls back.
        $this->database->query('LOCK TABLE {' . $table . '} IN ACCESS EXCLUSIVE MODE');
        if ($installed->getType() === 'telephone') {
          $this->checkPhoneColumns($table, $installed->getColumns() === self::LEGACY);
        }
      }
      $this->convertInPlace($entityTypeId, $tables, $keys, $installed, $definition, $mapping);
      $transaction->commitOrRelease();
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
   * Hashes every stored phone in key order without holding all rows.
   *
   * Rows are read in pages that continue after the last key seen, so memory
   * stays bounded and each page is an index range scan.
   *
   * @return array{0: int, 1: string}
   *   The row count and a SHA-256 digest of keys and exact values.
   */
  private function fingerprint(string $table, array $keys, string $column): array {
    [$first, $second] = $keys;
    $hash = hash_init('sha256');
    $count = 0;
    $last = NULL;
    do {
      $query = $this->database->select($table, 'c')->fields('c', $keys);
      $query->addField('c', $column, 'stored_phone');
      if ($last !== NULL) {
        $query->condition($query->orConditionGroup()
          ->condition('c.' . $first, $last[0], '>')
          ->condition($query->andConditionGroup()
            ->condition('c.' . $first, $last[0])
            ->condition('c.' . $second, $last[1], '>')));
      }
      $rows = $query->orderBy('c.' . $first)->orderBy('c.' . $second)
        ->range(0, self::PAGE)->execute()->fetchAll(FetchAs::List);
      foreach ($rows as $row) {
        hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
        $count++;
        $last = $row;
      }
    } while (count($rows) === self::PAGE);
    return [$count, hash_final($hash)];
  }

  /**
   * Reports whether this connection converts inside one DDL transaction.
   */
  private function transactionalDdl(): bool {
    return $this->database->driver() === 'pgsql' && $this->database->supportsTransactionalDDL();
  }

  /**
   * Classifies one table as legacy, converted, or mid-conversion.
   */
  private function phoneState(string $table, string $legacy, string $value, string $e164): string {
    $schema = $this->database->schema();
    $hasLegacy = $schema->fieldExists($table, $legacy);
    $hasValue = $schema->fieldExists($table, $value);
    $hasE164 = $schema->fieldExists($table, $e164);
    return match (TRUE) {
      $hasLegacy && !$hasValue && !$hasE164 => 'legacy',
      !$hasLegacy && $hasValue && $hasE164 => 'converted',
      !$hasLegacy && $hasValue => 'renamed',
      default => 'mixed',
    };
  }

  /**
   * Renames the stored column in place and records the new definition.
   *
   * No value is copied or rewritten. A rerun after an interruption continues
   * from the physical state. Values keyed by entity and revision ID must
   * match before and after.
   */
  private function convertInPlace(string $entityTypeId, array $tables, array $keys, FieldStorageDefinitionInterface $installed, FieldStorageDefinitionInterface $definition, DefaultTableMapping $mapping): void {
    $legacy = $mapping->getFieldColumnName($installed, 'value');
    $value = $mapping->getFieldColumnName($definition, 'value');
    $e164 = $mapping->getFieldColumnName($definition, 'e164');
    $columns = $definition->getColumns();
    if (!isset($columns['value'], $columns['e164'])) {
      throw new UpdateException('Unreviewed telephone storage definition.');
    }
    if ($legacy === $value) {
      // The installed field already has the Telephone 2 columns; only new
      // nullable columns are added. The single-column name cannot exist.
      $legacy = $installed->getName();
    }
    // A rename cannot be undone here, so refuse before DDL if any stored
    // value could be longer than the Telephone column.
    $legacyLength = $installed->getColumns()['value']['length'] ?? NULL;
    if (!is_int($legacyLength) || $legacyLength > ($columns['value']['length'] ?? 0)) {
      throw new UpdateException('The stored phone column is longer than the Telephone column.');
    }
    $schema = $this->database->schema();
    $before = [];
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]*$/D', $table)) {
        throw new UpdateException('Unreviewed contact source table.');
      }
      $state = $this->phoneState($table, $legacy, $value, $e164);
      if ($state === 'mixed') {
        throw new UpdateException('Telephone columns disagree with the installed definition.');
      }
      foreach ($keys as $key) {
        if (!$schema->fieldExists($table, $key)) {
          throw new UpdateException('Missing contact history column.');
        }
      }
      $before[$table] = $this->fingerprint($table, $keys, $state === 'legacy' ? $legacy : $value);
    }
    foreach ($tables as $table) {
      if ($this->phoneState($table, $legacy, $value, $e164) === 'legacy') {
        $schema->changeField($table, $legacy, $value, ['not null' => FALSE] + $columns['value']);
      }
      if (!$schema->fieldExists($table, $e164)) {
        $schema->addField($table, $e164, ['not null' => FALSE] + $columns['e164']);
      }
    }
    // The columns now hold the data. Core's shared-table creation adds only
    // what is missing, here the E.164 index and any new nullable Telephone
    // column, and records the field schema.
    // Updating the definition through core instead would test for data on the
    // renamed column and could rebuild columns that still hold history.
    $storage = $this->entities->getStorage($entityTypeId);
    $entityType = $this->entities->getDefinition($entityTypeId);
    if (!$storage instanceof SqlContentEntityStorage || !$entityType instanceof ContentEntityTypeInterface) {
      throw new UpdateException('Unreviewed contact source storage layout.');
    }
    $schemaHandler = new class($this->entities, $entityType, $storage, $this->database, $this->fields) extends SqlContentEntityStorageSchema {

      /**
       * Adds missing shared-table columns and indexes, then records them.
       */
      public function completeSharedField(FieldStorageDefinitionInterface $definition): void {
        $this->fieldStorageDefinitions[$definition->getName()] = $definition;
        $this->createSharedTableSchema($definition);
      }

    };
    $schemaHandler->completeSharedField($definition);
    $this->installedSchema->setLastInstalledFieldStorageDefinition($definition);
    $this->entities->clearCachedDefinitions();
    foreach ($tables as $table) {
      if ($this->fingerprint($table, $keys, $value) !== $before[$table]) {
        throw new UpdateException('Restored contact history differs from the source.');
      }
    }
    $updated = $this->definitions->getFieldStorageDefinition('phone', $entityTypeId);
    if (!$updated || $updated->getType() !== 'telephone' || $updated->getColumns() !== $columns) {
      throw new UpdateException('Telephone storage update did not complete.');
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
