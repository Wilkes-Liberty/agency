<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Component\Uuid\Uuid;
use Drupal\file\FileInterface;
use Drupal\mysql\Driver\Database\mysql\Connection as MysqlConnection;

/**
 * Qualifies existing conversion identity, agreement and account subjects.
 */
final class ConversionPreparation {

  /**
   * Constructs mapped storage and independent current authorization adapters.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared with opportunity conversion and account issuance.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed SQL entity storage.
   * @param array<string, string> $map
   *   Identity, profile and document mappings in CONVERSION_PREPARATION.md.
   * @param \Closure $identityEligible
   *   Current eligibility of a freshly locked identity entity.
   * @param \Closure $documents
   *   Identity-owned target_id/target_revision_id references.
   * @param \Closure $reachable
   *   Current private-file authorization, receiving file and identity.
   * @param \Closure $issue
   *   Account issuance with required evidence on this connection; receives the
   *   qualified profile ID and original request key. It must not commit the
   *   caller transaction.
   * @param \Closure|null $existingIssueProof
   *   Read-only verification of an existing account, receiving its profile ID.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $map,
    private readonly \Closure $identityEligible,
    private readonly \Closure $documents,
    private readonly \Closure $reachable,
    private readonly \Closure $issue,
    private readonly ?\Closure $existingIssueProof = NULL,
  ) {
    foreach ([
      'identity_type', 'profile_type', 'profile_bundle', 'profile_owner_field',
      'document_type', 'document_bundle', 'document_published_field',
      'document_kind_field', 'document_file_field',
    ] as $key) {
      if (!isset($map[$key]) || !is_string($map[$key])
        || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $map[$key])) {
        throw new \InvalidArgumentException('Invalid conversion preparation mapping.');
      }
    }
  }

  /**
   * Checks current identity on exact conversion replay under the caller lock.
   */
  public function eligible(int $identityId): bool {
    $this->fence([$this->map['identity_type']]);
    $proofs = [];
    $this->snapshot($this->map['identity_type'], $identityId, $proofs);
    $eligible = (bool) ($this->identityEligible)($this->locked($this->map['identity_type'], $identityId));
    foreach ($proofs as $proof) {
      $proof->verify();
    }
    return $eligible;
  }

  /**
   * Qualifies current sources, issues the account and returns signed revision.
   */
  public function prepare(int $identityId, int $documentId, string $request): int {
    [$profile, $document] = $this->subjects($identityId, $documentId);
    ($this->issue)((int) $profile->id(), $request);
    return (int) $document->getRevisionId();
  }

  /**
   * Issues through an adapter that retains a read-only final effect verifier.
   *
   * @return array{revision: int, verify: \Closure}
   *   Selected revision and provider-owned account issuance verification.
   */
  public function prepareVerified(int $identityId, int $documentId, string $request): array {
    [$profile, $document, , $subjectsVerify] = $this->subjects($identityId, $documentId);
    $verify = ($this->issue)((int) $profile->id(), $request);
    if (!$verify instanceof \Closure) {
      throw new \LogicException('conversion_issuance_proof_required');
    }
    $subjectsVerify();
    return [
      'revision' => (int) $document->getRevisionId(),
      'verify' => static function () use ($verify, $subjectsVerify): void {
        $verify();
        $subjectsVerify();
      },
    ];
  }

  /**
   * Requires the native caller's exact storage context and user identity kind.
   */
  public function assertComposition(Connection $database, EntityTypeManagerInterface $entities): void {
    if ($database !== $this->database || $entities !== $this->entities || $this->map['identity_type'] !== 'user'
      || $this->existingIssueProof === NULL) {
      throw new \LogicException('conversion_composition_mismatch');
    }
  }

  /**
   * Requalifies current document access without issuing an account again.
   *
   * @return array{target_type: string, target_id: int, target_uuid: string, revision: int}
   *   Provider-owned identity and the selected approved document revision.
   */
  public function documentBinding(int $identityId, int $documentId): array {
    return $this->documentProof($identityId, $documentId)['binding'];
  }

  /**
   * Captures qualified predicates for callback-free terminal verification.
   *
   * @return array{binding: array{target_type: string, target_id: int, target_uuid: string, revision: int}, verify: \Closure, stable_verify: \Closure, profile: int, subjects: array{profile: array{int, string, int}, identity: array{int, string}, file: array{int, string}}}
   *   Binding, full and issuance-stable proofs, and existing profile identity.
   *   Check the full proof before issuance. The stable proof permits account
   *   profile updates while retaining identity, document and file predicates.
   */
  public function documentProof(int $identityId, int $documentId): array {
    [$profile, $document, $verify, $stableVerify, $subjects] = $this->subjects($identityId, $documentId);
    if (!Uuid::isValid($document->uuid())) {
      throw new \LogicException('conversion_document_identity_invalid');
    }
    return [
      'binding' => [
        'target_type' => $this->map['document_type'],
        'target_id' => (int) $document->id(),
        'target_uuid' => $document->uuid(),
        'revision' => (int) $document->getRevisionId(),
      ],
      'verify' => $verify,
      'stable_verify' => $stableVerify,
      'profile' => (int) $profile->id(),
      'subjects' => $subjects,
    ];
  }

  /**
   * Retrieves existing issuance verification without using a new retry key.
   */
  public function existingProof(int $profileId): \Closure {
    $verify = $this->existingIssueProof === NULL ? NULL : ($this->existingIssueProof)($profileId);
    if (!$verify instanceof \Closure) {
      throw new \LogicException('conversion_issuance_proof_required');
    }
    return $verify;
  }

  /**
   * Qualifies existing identity, profile and signed-file predicates under lock.
   *
   * @return array{\Drupal\Core\Entity\ContentEntityInterface, \Drupal\Core\Entity\ContentEntityInterface, \Closure, \Closure, array{profile: array{int, string, int}, identity: array{int, string}, file: array{int, string}}}
   *   Profile, document, all predicates and predicates stable across issuance.
   */
  private function subjects(int $identityId, int $documentId): array {
    $this->fence([$this->map['identity_type'], $this->map['profile_type'], $this->map['document_type'], 'file']);
    $proofs = [];
    // Capture every selected provider before the first entity load or policy
    // callback. A callback for one subject may otherwise rewrite a later one
    // before its original predicates have been recorded.
    $this->snapshot($this->map['identity_type'], $identityId, $proofs);
    $this->snapshot($this->map['document_type'], $documentId, $proofs);
    $stableProofs = $proofs;
    $profileStorage = $this->entities->getStorage($this->map['profile_type']);
    if (!$profileStorage instanceof SqlEntityStorageInterface || !$profileStorage->getTableMapping() instanceof DefaultTableMapping) {
      throw new \LogicException('conversion_proof_storage_unqualified');
    }
    $mapping = $profileStorage->getTableMapping();
    $ownerField = $this->map['profile_owner_field'];
    $ownerTable = $mapping->getFieldTableName($ownerField);
    $ownerColumn = $mapping->getColumnNames($ownerField)['target_id'];
    $proofs[] = ConversionSubjectProof::capture($this->database, [[$ownerTable, [$ownerColumn => $identityId]]]);
    $bundleKey = $this->entities->getDefinition($this->map['profile_type'])->getKey('bundle');
    if (!$bundleKey) {
      throw new \LogicException('Conversion profile bundle mapping is unavailable.');
    }
    $bundleColumns = $mapping->getColumnNames($bundleKey);
    if (count($bundleColumns) !== 1) {
      throw new \LogicException('Conversion profile bundle mapping is unavailable.');
    }
    $bundleProperty = array_key_first($bundleColumns);
    $ownerId = $this->fieldIdColumn($this->map['profile_type'], $ownerTable);
    $stableProofs[] = ConversionSubjectProof::capture($this->database, [
      [$ownerTable, [$ownerColumn => $identityId], [$ownerId, $ownerColumn]],
    ]);
    $query = $this->database->select($ownerTable, 'p')->fields('p', [$ownerId])->condition($ownerColumn, $identityId);
    $query->forUpdate();
    $ids = [];
    foreach (array_unique($query->execute()->fetchCol()) as $candidateId) {
      $candidateId = (int) $candidateId;
      $this->snapshot($this->map['profile_type'], $candidateId, $proofs);
      // Account issuance may change the profile revision and account value,
      // but never the selected profile's identity, kind or owner population.
      foreach ([$bundleKey, $this->entities->getDefinition($this->map['profile_type'])->getKey('uuid')] as $field) {
        $table = $mapping->getFieldTableName($field);
        $stableProofs[] = ConversionSubjectProof::capture($this->database, [
          [
            $table,
            [$this->fieldIdColumn($this->map['profile_type'], $table) => $candidateId],
            array_values($mapping->getColumnNames($field)),
          ],
        ]);
      }
      if (in_array($this->map['profile_bundle'], $this->fieldValues($this->map['profile_type'], $candidateId, $bundleKey, $bundleProperty), TRUE)) {
        $ids[] = $candidateId;
      }
    }
    $fileIds = $this->fieldValues($this->map['document_type'], $documentId, $this->map['document_file_field'], 'target_id');
    $digests = [];
    foreach (array_unique($fileIds) as $fileId) {
      $fileProofs = [];
      $this->snapshot('file', (int) $fileId, $fileProofs);
      $proofs = array_merge($proofs, $fileProofs);
      $stableProofs = array_merge($stableProofs, $fileProofs);
      foreach ($this->fieldValues('file', (int) $fileId, 'uri', 'value') as $uri) {
        if (!is_string($uri) || !str_starts_with($uri, 'private://')) {
          throw new \InvalidArgumentException('Current permanent private SOW access is required.');
        }
        $digests[$uri] = NULL;
      }
    }
    foreach ($digests as $uri => &$digest) {
      $digest = @hash_file('sha256', $uri);
      if (!is_string($digest)) {
        throw new \InvalidArgumentException('Current signed SOW bytes are unavailable.');
      }
    }
    unset($digest);
    $identity = $this->locked($this->map['identity_type'], $identityId);
    if (!(($this->identityEligible)(clone $identity))) {
      throw new \InvalidArgumentException('Current commercial identity is not eligible.');
    }
    $profile = count($ids) === 1
      ? $this->locked($this->map['profile_type'], (int) reset($ids)) : NULL;
    if ($profile && ($profile->bundle() !== $this->map['profile_bundle']
      || (int) $profile->get($this->map['profile_owner_field'])->target_id !== $identityId)) {
      throw new \LogicException('The commercial profile identity changed; reload conversion.');
    }
    $document = $this->locked($this->map['document_type'], $documentId);
    $owned = FALSE;
    foreach (($this->documents)(clone $identity) as $reference) {
      $owned = $owned || (int) ($reference['target_id'] ?? 0) === $documentId
        && (int) ($reference['target_revision_id'] ?? 0) === (int) $document->getRevisionId();
    }
    if (!$owned || $document->bundle() !== $this->map['document_bundle']
      || !(bool) $document->get($this->map['document_published_field'])->value
      || $document->get($this->map['document_kind_field'])->value !== 'sow'
      || $document->get($this->map['document_file_field'])->isEmpty()) {
      throw new \InvalidArgumentException('Choose the identity-owned, approved signed SOW document.');
    }
    $file = $this->locked('file', (int) $document->get($this->map['document_file_field'])->target_id);
    if (!$file instanceof FileInterface || !$file->isPermanent()
      || !str_starts_with($file->getFileUri(), 'private://')
      || !isset($digests[$file->getFileUri()])
      || !(($this->reachable)(clone $file, clone $identity))) {
      throw new \InvalidArgumentException('Current permanent private SOW access is required.');
    }
    if (!$profile) {
      throw new \LogicException('Assign exactly one existing commercial profile before conversion.');
    }
    $verify = static function () use ($proofs, $digests): void {
      foreach ($proofs as $proof) {
        $proof->verify();
      }
      foreach ($digests as $uri => $digest) {
        if (@hash_file('sha256', $uri) !== $digest) {
          throw new \LogicException('conversion_document_bytes_changed');
        }
      }
    };
    $verify();
    // Issuance may update the account profile. It may not replace the selected
    // identity, document or file bytes while retaining the same document VID.
    $stableVerify = static function () use ($stableProofs, $digests): void {
      foreach ($stableProofs as $proof) {
        $proof->verify();
      }
      foreach ($digests as $uri => $digest) {
        if (@hash_file('sha256', $uri) !== $digest) {
          throw new \LogicException('conversion_document_bytes_changed');
        }
      }
    };
    return [
      $profile,
      $document,
      $verify,
      $stableVerify,
      [
        'profile' => [(int) $profile->id(), (string) $profile->uuid(), (int) $profile->getRevisionId()],
        'identity' => [(int) $identity->id(), (string) $identity->uuid()],
        'file' => [(int) $file->id(), (string) $file->uuid()],
      ],
    ];
  }

  /**
   * Reads the session isolation level on MySQL and MariaDB.
   *
   * MariaDB before 11.1 names the variable tx_isolation; MySQL 8.0 removed
   * that name in favor of transaction_isolation.
   */
  private function mysqlIsolationQuery(): string {
    $database = $this->database;
    if ($database instanceof MysqlConnection && $database->isMariaDb()
      && version_compare($database->version(), '11.1', '<')) {
      return 'SELECT @@tx_isolation';
    }
    return 'SELECT @@transaction_isolation';
  }

  /**
   * Freezes source predicates, including new profile and dedicated field rows.
   *
   * Entity row locks alone do not protect owner uniqueness or field insertions.
   * This low-frequency operator command deliberately uses a conservative fence.
   */
  private function fence(array $types): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Conversion preparation requires a caller transaction.');
    }
    $driver = $this->database->driver();
    $isolation = match ($driver) {
      'pgsql' => $this->database->query('SHOW transaction_isolation')->fetchField(),
      'mysql' => $this->database->query($this->mysqlIsolationQuery())->fetchField(),
      default => '',
    };
    $isolation = strtolower(str_replace('-', ' ', (string) $isolation));
    if (($driver === 'pgsql' && $isolation !== 'read committed')
      || ($driver === 'mysql' && $isolation !== 'serializable')
      || !in_array($driver, ['pgsql', 'mysql'], TRUE)) {
      throw new \LogicException('Configure PostgreSQL READ COMMITTED or MySQL SERIALIZABLE before starting conversion.');
    }
    $tables = [];
    foreach (array_unique($types) as $type) {
      $storage = $this->entities->getStorage($type);
      if (!$storage instanceof SqlEntityStorageInterface) {
        throw new \LogicException('Conversion requires SQL source storage.');
      }
      foreach ($storage->getTableMapping()->getTableNames() as $table) {
        $tables[$table] = $table;
      }
    }
    ksort($tables, SORT_STRING);
    if ($driver === 'pgsql') {
      $names = array_map(static fn(string $table): string => '{' . $table . '}', array_values($tables));
      $this->database->query('LOCK TABLE ' . implode(', ', $names) . ' IN SHARE ROW EXCLUSIVE MODE');
      return;
    }
    // SERIALIZABLE makes subsequent entity reads current locking reads, and
    // these full-range next-key locks also exclude inserts into empty ranges.
    // Never use LOCK TABLES here: it implicitly commits a MySQL transaction.
    foreach ($tables as $table) {
      $query = $this->database->select($table, 's')->fields('s');
      $query->forUpdate();
      $query->execute();
    }
  }

  /**
   * Locks and refreshes a mapped source without completing the caller scope.
   */
  private function locked(string $type, int $id): ContentEntityInterface {
    $storage = $this->entities->getStorage($type);
    $storage->resetCache([$id]);
    $entity = $storage->loadUnchanged($id);
    if (!$entity instanceof ContentEntityInterface || $entity->getEntityTypeId() !== $type || (int) $entity->id() !== $id) {
      throw new \LogicException('Conversion storage returned an invalid subject.');
    }
    $fields = array_fill_keys(array_filter($entity->getEntityType()->getKeys()), NULL);
    if ($type === $this->map['identity_type']) {
      // Eligibility and document ownership adapters can consume any stored
      // identity field, including roles and compound document references.
      foreach ($entity->getFieldDefinitions() as $name => $field) {
        if (!$field->isComputed() && !$field->getFieldStorageDefinition()->hasCustomStorage()) {
          $fields[$name] = NULL;
        }
      }
    }
    if ($type === $this->map['profile_type']) {
      $fields[$this->map['profile_owner_field']] = 'target_id';
    }
    if ($type === $this->map['document_type']) {
      $fields[$this->map['document_published_field']] = 'value';
      $fields[$this->map['document_kind_field']] = 'value';
      $fields[$this->map['document_file_field']] = 'target_id';
    }
    if ($type === 'file') {
      $fields += ['uri' => 'value', 'status' => 'value'];
    }
    foreach ($fields as $name => $property) {
      if ($entity->hasField($name) && !$entity->getFieldDefinition($name)->isComputed()) {
        $this->assertHydratedField($entity, $name, $property);
      }
    }
    return clone $entity;
  }

  /**
   * Refuses load-hook changes to the mapped stored predicates.
   */
  private function assertHydratedField(ContentEntityInterface $entity, string $field, ?string $property): void {
    $definition = $entity->getFieldDefinition($field)->getFieldStorageDefinition();
    if ($property === NULL) {
      foreach (array_keys($definition->getColumns()) as $column) {
        $this->assertHydratedField($entity, $field, $column);
      }
      return;
    }
    $schema = $definition->getColumns()[$property];
    $normalize = static function ($value, bool $stored = FALSE) use ($schema): string {
      if (!empty($schema['serialize'])) {
        return $stored ? (string) $value : serialize($value);
      }
      return in_array($schema['type'], ['int', 'serial'], TRUE) ? (string) (int) $value : (string) $value;
    };
    $actual = [];
    foreach ($entity->get($field) as $item) {
      if ($item->get($property)->getValue() !== NULL) {
        $actual[] = $normalize($item->get($property)->getValue());
      }
    }
    foreach ($definition->isRevisionable() && $entity->getEntityType()->isRevisionable() ? [FALSE, TRUE] : [FALSE] as $history) {
      $stored = $this->fieldValues($entity->getEntityTypeId(), (int) $entity->id(), $field, $property,
        $entity->language()->getId(), $history ? (int) $entity->getRevisionId() : NULL);
      $stored = array_map(static fn($value): string => $normalize($value, TRUE),
        array_values(array_filter($stored, static fn($value): bool => $value !== NULL)));
      if ($actual !== $stored) {
        throw new \LogicException('conversion_provider_hydration_changed');
      }
    }
  }

  /**
   * Captures a provider without entity hydration or policy callbacks.
   */
  private function snapshot(string $type, int $id, array &$proofs): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Conversion preparation requires a caller transaction.');
    }
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    if (!$table || !$key || $id < 1
      || $type === $this->map['document_type'] && !$definition->isRevisionable()) {
      throw new \LogicException('Conversion preparation requires mapped SQL subjects.');
    }
    $columns = [$key];
    if ($definition->isRevisionable()) {
      $columns[] = $definition->getKey('revision');
    }
    $query = $this->database->select($table, 'e')->fields('e', $columns)->condition($key, $id);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new \LogicException('Conversion subject is unavailable.');
    }
    $proofs[] = ConversionSubjectProof::entity($this->database, $this->entities, $type, $id,
      $definition->isRevisionable() ? (int) $row[$definition->getKey('revision')] : NULL);
  }

  /**
   * Reads mapped current field values without invoking entity load hooks.
   */
  private function fieldValues(string $type, int $id, string $field, string $property, ?string $language = NULL, ?int $revision = NULL): array {
    $storage = $this->entities->getStorage($type);
    if (!$storage instanceof SqlEntityStorageInterface || !$storage->getTableMapping() instanceof DefaultTableMapping) {
      throw new \LogicException('conversion_proof_storage_unqualified');
    }
    $mapping = $storage->getTableMapping();
    $table = $mapping->getFieldTableName($field);
    $idColumn = $this->fieldIdColumn($type, $table);
    if ($revision !== NULL) {
      $definition = $this->entities->getDefinition($type);
      if ($table === $definition->getBaseTable()) {
        $table = $definition->getRevisionTable();
      }
      elseif ($table === $definition->getDataTable()) {
        $table = $definition->getRevisionDataTable();
      }
      else {
        $tables = array_values(array_diff($mapping->getAllFieldTableNames($field), [$table]));
        $table = count($tables) === 1 ? reset($tables) : NULL;
      }
      if (!$table) {
        throw new \LogicException('conversion_proof_storage_unqualified');
      }
    }
    $column = $mapping->getColumnNames($field)[$property];
    $query = $this->database->select($table, 'f')->fields('f', [$column])
      ->condition($idColumn, $id);
    $columns = $mapping->getAllColumns($table);
    if ($revision !== NULL) {
      $revisionColumn = $idColumn === 'entity_id' ? 'revision_id'
        : array_values($mapping->getColumnNames($this->entities->getDefinition($type)->getKey('revision')))[0];
      $query->condition($revisionColumn, $revision);
    }
    if ($language !== NULL && in_array('langcode', $columns, TRUE)) {
      $query->condition('langcode', $language);
    }
    if (in_array('deleted', $columns, TRUE)) {
      $query->condition('deleted', 0);
    }
    if (in_array('delta', $columns, TRUE)) {
      $query->orderBy('delta');
    }
    $query->forUpdate();
    return $query->execute()->fetchCol();
  }

  /**
   * Resolves current shared or dedicated field ownership from SQL metadata.
   */
  private function fieldIdColumn(string $type, string $table): string {
    $definition = $this->entities->getDefinition($type);
    $storage = $this->entities->getStorage($type);
    if (!$storage instanceof SqlEntityStorageInterface || !$storage->getTableMapping() instanceof DefaultTableMapping) {
      throw new \LogicException('conversion_proof_storage_unqualified');
    }
    return in_array($table, [$definition->getBaseTable(), $definition->getDataTable()], TRUE)
      ? array_values($storage->getTableMapping()->getColumnNames($definition->getKey('id')))[0]
      : 'entity_id';
  }

}
