<?php

declare(strict_types=1);

namespace Drupal\agency_migrate;

use Drupal\agency\Storage\TransactionBoundary;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;

/**
 * Allocates every ordinary save in a trusted shared source/target namespace.
 *
 * Select this handler for every participating type, including legacy sources.
 * Trusted definitions declare agency_shared_identity (domain, space, owner,
 * states). Business permissions remain the entity/command owner's duty. This
 * handler grants none and never enables an unqualified source writer fence.
 */
final class SharedIdentityStorage extends OperationSqlContentEntityStorage {

  /**
   * Current domain authority on the storage connection.
   */
  protected AuthorityRegister $authority;

  /**
   * Qualified namespace reservations shared by every enrolled writer.
   */
  protected SharedIdentityAllocator $allocator;

  /**
   * Private per-save operation identifiers.
   */
  protected UuidInterface $uuidGenerator;

  /**
   * The runtime enrollment. Active schema may predate host enrollment.
   */
  protected ?array $identityRule = NULL;

  /**
   * Active save scopes and their assigned revisions, bound to the exact object.
   *
   * @var \WeakMap<\Drupal\Core\Entity\EntityInterface, array{depth: int, revision: int|null}>|null
   */
  protected ?\WeakMap $saveScopes = NULL;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->authority = $container->get('agency_migrate.authority');
    $instance->allocator = $container->get('agency_migrate.shared_identity_allocator');
    $instance->uuidGenerator = $container->get('uuid');
    $rule = $entity_type->get('agency_shared_identity');
    // Core deliberately keeps the last-installed schema in the SQL handler.
    // Capture the live enrollment only when both definitions agree on identity.
    if (is_array($rule)
      && $entity_type->getBaseTable() === $instance->entityType->getBaseTable()
      && $entity_type->getRevisionTable() === $instance->entityType->getRevisionTable()
      && $entity_type->getKey('id') === $instance->entityType->getKey('id')
      && $entity_type->getKey('revision') === $instance->entityType->getKey('revision')
      && $entity_type->getKey('uuid') === $instance->entityType->getKey('uuid')) {
      $instance->identityRule = $rule;
    }
    return $instance;
  }

  /**
   * Rolls back allocation and records on exceptions and hook errors.
   */
  public function save(EntityInterface $entity) {
    $this->saveScopes ??= new \WeakMap();
    $scope = $this->saveScopes[$entity] ?? ['depth' => 0, 'revision' => NULL];
    $scope['depth']++;
    $this->saveScopes[$entity] = $scope;
    $transaction = $this->database->startTransaction();
    try {
      if ($entity instanceof ContentEntityInterface && !$entity->isNew()
        && $entity->getRevisionId() !== NULL
        && (int) $entity->getRevisionId() !== (int) $entity->getLoadedRevisionId()
        && (int) $entity->getRevisionId() !== $scope['revision']) {
        throw new EntityStorageException('allocation_explicit_identity');
      }
      // Core updates the loaded revision only after post-save hooks return.
      // A nested save of this same object already owns the persisted revision.
      if ($entity instanceof ContentEntityInterface && $scope['depth'] > 1
        && $scope['revision'] === (int) $entity->getRevisionId()) {
        $entity->updateLoadedRevisionId();
      }
      $result = parent::save($entity);
      TransactionBoundary::commit($transaction);
      return $result;
    }
    catch (\Throwable $exception) {
      $transaction?->rollBack();
      $this->resetCache($entity->id() === NULL ? NULL : [$entity->id()]);
      throw new EntityStorageException($exception->getMessage(), (int) $exception->getCode(), $exception);
    }
    finally {
      $scope = $this->saveScopes[$entity];
      if (--$scope['depth'] === 0) {
        unset($this->saveScopes[$entity]);
      }
      else {
        $this->saveScopes[$entity] = $scope;
      }
    }
  }

  /**
   * Forces a fresh revision before core prepares translation metadata.
   */
  protected function doSave($id, EntityInterface $entity) {
    if (!$entity instanceof ContentEntityInterface || !$this->entityType->isRevisionable()) {
      throw new EntityStorageException('allocation_unqualified');
    }
    if ($entity->isNew() && ($entity->id() !== NULL || $entity->getRevisionId() !== NULL)) {
      throw new EntityStorageException('allocation_explicit_identity');
    }
    $assigned = $this->assignedRevision($entity);
    if (!$entity->isNew() && $entity->getRevisionId() !== NULL
      && (int) $entity->getRevisionId() !== (int) $entity->getLoadedRevisionId()
      && (int) $entity->getRevisionId() !== $assigned) {
      throw new EntityStorageException('allocation_explicit_identity');
    }
    $entity->setNewRevision(TRUE);
    return parent::doSave($id, $entity);
  }

  /**
   * Reserves after presave hooks, immediately before SQL field persistence.
   */
  protected function doSaveFieldItems(ContentEntityInterface $entity, array $names = []): void {
    // Core calls this again with field names after a field postSave() asks to
    // store the identifier it just received. That write updates the reserved
    // revision in place and must not allocate another one.
    if ($names !== []) {
      parent::doSaveFieldItems($entity, $names);
      return;
    }
    $rule = $this->identityRule;
    if (!is_array($rule) || count($rule) !== 4
      || !is_string($rule['domain'] ?? NULL) || !is_string($rule['space'] ?? NULL)
      || !is_string($rule['owner'] ?? NULL) || !is_array($rule['states'] ?? NULL)
      || !$this->entityType->isRevisionable() || !$entity->isDefaultRevision()) {
      throw new EntityStorageException('allocation_unqualified');
    }
    $current = $this->authority->lockOperationAuthority($this->database, $rule['domain']);
    if ($current === NULL || !in_array($current['state'], $rule['states'], TRUE)) {
      throw new EntityStorageException('allocation_authority_changed');
    }
    if ($entity->isNew()) {
      if ($entity->id() !== NULL || $entity->getRevisionId() !== NULL) {
        throw new EntityStorageException('allocation_explicit_identity');
      }
    }
    else {
      // Locking read observes the current head after any competing writer.
      $query = $this->database->select($this->baseTable, 'e')->fields('e', [$this->revisionKey, $this->uuidKey])
        ->condition($this->idKey, $entity->id());
      $query->forUpdate();
      $stored = $query->execute()->fetchAssoc();
      if ($stored === FALSE || $stored[$this->uuidKey] !== $entity->uuid()) {
        throw new EntityStorageException('allocation_identity_changed');
      }
      $assigned = $this->assignedRevision($entity);
      $storedRevision = (int) $stored[$this->revisionKey];
      $loadedRevision = (int) $entity->getLoadedRevisionId();
      if ($storedRevision !== $loadedRevision && $storedRevision !== $assigned) {
        throw new EntityStorageException('allocation_stale_revision');
      }
      $revision = $entity->getRevisionId();
      if ($revision !== NULL && (int) $revision !== $loadedRevision && (int) $revision !== $assigned) {
        throw new EntityStorageException('allocation_explicit_identity');
      }
    }
    // The storage operation is not a public retry API. Command receipts own
    // retries; a rolled-back save also rolls back these private reservations.
    $operation = $this->uuidGenerator->generate();
    if ($entity->isNew()) {
      $entity->set($this->idKey, $this->allocator->reserve(
        $rule['domain'],
        $current['version'],
        $current['state'],
        $rule['space'],
        'id',
        $rule['owner'],
        $entity->uuid(),
        $operation,
        TRUE,
      ));
    }
    $entity->set($this->revisionKey, $this->allocator->reserve(
      $rule['domain'],
      $current['version'],
      $current['state'],
      $rule['space'],
      'revision',
      $rule['owner'],
      $entity->uuid(),
      $operation,
      TRUE,
    ));
    $scope = $this->saveScopes[$entity];
    $scope['revision'] = (int) $entity->getRevisionId();
    $this->saveScopes[$entity] = $scope;
    parent::doSaveFieldItems($entity, $names);
  }

  /**
   * Revision assigned to this exact object during its still-active save.
   */
  private function assignedRevision(ContentEntityInterface $entity): ?int {
    return $this->saveScopes[$entity]['revision'] ?? NULL;
  }

  /**
   * History removal is not an ordinary storage operation.
   */
  public function delete(array $entities): void {
    if ($entities !== []) {
      throw new EntityStorageException('allocation_retention_required');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteRevision($revision_id): void {
    throw new EntityStorageException('allocation_retention_required');
  }

  /**
   * Restoration needs qualified lineage rather than new identity allocation.
   */
  public function restore(EntityInterface $entity): void {
    throw new EntityStorageException('allocation_restoration_required');
  }

}
