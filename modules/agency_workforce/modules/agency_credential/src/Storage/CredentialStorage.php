<?php

declare(strict_types=1);

namespace Drupal\agency_credential\Storage;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;

/**
 * Preserves identifiers and history for credential records.
 *
 * Occupied integer ids, UUIDs and revision ids are refused on create. A
 * claim changes only through a new revision; a verification decision is
 * never edited. Neither record type can be deleted.
 */
final class CredentialStorage extends SqlContentEntityStorage {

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
  protected function doSave($id, EntityInterface $entity) {
    if ($entity->isNew() && $entity instanceof ContentEntityInterface) {
      $this->refuseOccupiedIdentifiers($entity);
    }
    if (!$entity->isNew()) {
      $this->refuseOverwrite($entity);
    }
    return parent::doSave($id, $entity);
  }

  /**
   * {@inheritdoc}
   */
  public function delete(array $entities): void {
    if ($entities) {
      throw new EntityStorageException('history');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteRevision($revision_id): void {
    throw new EntityStorageException('history');
  }

  /**
   * Refuses edits that would replace stored history.
   */
  private function refuseOverwrite(EntityInterface $entity): void {
    if (!$this->entityType->isRevisionable()
      || !$entity instanceof ContentEntityInterface
      || !$entity->isNewRevision()) {
      throw new EntityStorageException('history');
    }
  }

  /**
   * Fails closed when an explicit identifier is already stored.
   */
  private function refuseOccupiedIdentifiers(
    ContentEntityInterface $entity,
  ): void {
    $id_key = $this->entityType->getKey('id');
    $explicit_id = $entity->id();
    if (is_numeric($explicit_id) && (int) $explicit_id > 0) {
      $occupied = (int) $this->getQuery()
        ->accessCheck(FALSE)
        ->condition($id_key, (int) $explicit_id)
        ->range(0, 1)
        ->count()
        ->execute();
      if ($occupied > 0) {
        throw new EntityStorageException('collision');
      }
    }

    $uuid_key = $this->entityType->getKey('uuid');
    $uuid = $entity->uuid();
    if (is_string($uuid) && $uuid !== '') {
      $occupied = (int) $this->getQuery()
        ->accessCheck(FALSE)
        ->condition($uuid_key, $uuid)
        ->range(0, 1)
        ->count()
        ->execute();
      if ($occupied > 0) {
        throw new EntityStorageException('collision');
      }
    }

    if (!$this->entityType->isRevisionable()) {
      return;
    }
    $revision_key = $this->entityType->getKey('revision');
    $revision_id = $entity->getRevisionId();
    if (!is_numeric($revision_id) || (int) $revision_id < 1) {
      return;
    }
    $occupied = (int) $this->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition($revision_key, (int) $revision_id)
      ->range(0, 1)
      ->count()
      ->execute();
    if ($occupied > 0) {
      throw new EntityStorageException('collision');
    }
  }

}
