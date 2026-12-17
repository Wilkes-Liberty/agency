<?php

declare(strict_types=1);

namespace Drupal\agency_availability\Storage;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Indexes the reference columns that capacity reads filter on.
 */
final class AvailabilitySchema extends SqlContentEntityStorageSchema {

  /**
   * {@inheritdoc}
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE) {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $table = $entity_type->getBaseTable();
    $indexes = match ($entity_type->id()) {
      'agency_availability' => ['person_lookup' => ['person_uuid']],
      'agency_availability_hold' => ['offer_lookup' => ['availability_uuid']],
      default => [],
    };
    foreach ($indexes as $name => $columns) {
      $schema[$table]['indexes'][$name] = $columns;
    }
    return $schema;
  }

}
