<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Storage;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;

/**
 * Append-only proposal storage.
 *
 * Refuses occupied ids, UUIDs and revision ids on create. Revisionable
 * records change only by appending a revision. Non-revisionable records
 * are immutable once stored. No record or revision can be deleted.
 */
final class AppendOnlyStorage extends SqlContentEntityStorage {

  /**
   * {@inheritdoc}
   */
  public function restore(EntityInterface $entity): void {
    if ($entity instanceof ContentEntityInterface) {
      $this->refuseOccupiedIdentifiers($entity);
    }
    parent::restore($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function delete(array $entities): void {
    if ($entities !== []) {
      throw new EntityStorageException('append_only');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteRevision($revision_id): void {
    throw new EntityStorageException('append_only');
  }

  /**
   * {@inheritdoc}
   */
  protected function doSave($id, EntityInterface $entity) {
    if ($entity instanceof ContentEntityInterface) {
      if ($entity->isNew()) {
        $this->refuseOccupiedIdentifiers($entity);
      }
      elseif (!$this->entityType->isRevisionable() || !$entity->isNewRevision()) {
        throw new EntityStorageException('append_only');
      }
    }
    return parent::doSave($id, $entity);
  }

  /**
   * Fails closed when an explicit identifier is already stored.
   */
  private function refuseOccupiedIdentifiers(
    ContentEntityInterface $entity,
  ): void {
    $id_key = $this->entityType->getKey('id');
    $explicit_id = $entity->id();
    if (is_numeric($explicit_id) && (int) $explicit_id > 0
      && $this->occupied($id_key, (int) $explicit_id, FALSE)) {
      throw new EntityStorageException('collision');
    }
    $uuid = $entity->uuid();
    if (is_string($uuid) && $uuid !== ''
      && $this->occupied($this->entityType->getKey('uuid'), $uuid, FALSE)) {
      throw new EntityStorageException('collision');
    }
    if (!$this->entityType->isRevisionable()) {
      return;
    }
    $revision_id = $entity->getRevisionId();
    if (is_numeric($revision_id) && (int) $revision_id > 0
      && $this->occupied($this->entityType->getKey('revision'), (int) $revision_id, TRUE)) {
      throw new EntityStorageException('collision');
    }
  }

  /**
   * Whether a key value is already stored.
   */
  private function occupied(string $key, int|string $value, bool $revisions): bool {
    $query = $this->getQuery()->accessCheck(FALSE);
    if ($revisions) {
      $query->allRevisions();
    }
    return (int) $query->condition($key, $value)->range(0, 1)->count()->execute() > 0;
  }

}
