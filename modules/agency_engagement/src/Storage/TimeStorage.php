<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Storage;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\agency_engagement\Migration\TimeHistoryImporter;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;

/**
 * Ordinary storage calls cannot delete history or restore unqualified records.
 */
final class TimeStorage extends SqlContentEntityStorage {

  /**
   * {@inheritdoc}
   */
  public function deleteRevision($revision_id): void {
    throw new \LogicException('Agency time retention is not available.');
  }

  /**
   * {@inheritdoc}
   */
  public function restore(EntityInterface $entity): void {
    if (!$entity instanceof TimeRecord || !TimeHistoryImporter::permits($this->database, $entity)) {
      throw new \LogicException('Agency time restoration requires qualified lineage.');
    }
    parent::restore($entity);
  }

  /**
   * Verifies import and storage use the cutover's exact connection.
   */
  public function importConnection(): Connection {
    return $this->database;
  }

}
