<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Utility\UpdateException;

/**
 * Adds missing native values without replacing populated field storage.
 *
 * Every existing addition and entity contract is checked before mutation.
 * Completed additions may be retried. This does not claim transactional DDL
 * rollback or recovery from an interrupted individual driver schema operation.
 */
final class PipelineStorageUpgrade {

  public function __construct(
    private readonly EntityDefinitionUpdateManagerInterface $updates,
    private readonly EntityTypeManagerInterface $entities,
    private readonly EntityFieldManagerInterface $fields,
  ) {}

  /**
   * Installs reviewed empty additions, then records revision metadata mappings.
   */
  public function apply(): void {
    $plans = [];
    foreach (['agency_opportunity' => Opportunity::class, 'agency_activity' => Activity::class] as $type => $class) {
      $installed = $this->updates->getEntityType($type);
      if ($installed === NULL) {
        continue;
      }
      $current = $this->entities->getDefinition($type);
      if (!$installed instanceof ContentEntityTypeInterface || !$current instanceof ContentEntityTypeInterface
        || !$installed->isRevisionable() || $installed->isTranslatable()
        || $installed->getBaseTable() !== $type || $installed->getRevisionTable() !== $type . '_revision'
        || $installed->getKeys() !== $current->getKeys() || $installed->getClass() !== $class
        || $installed->getStorageClass() !== $current->getStorageClass()
        || $current->getClass() !== $class || !$current->isRevisionable() || $current->isTranslatable()
        || $current->getBaseTable() !== $type || $current->getRevisionTable() !== $type . '_revision') {
        throw new UpdateException('Unreviewed native pipeline entity layout.');
      }
      $metadata = [
        'revision_created' => 'revision_created',
        'revision_default' => 'revision_default',
        'revision_user' => 'revision_user',
        'revision_log_message' => 'revision_log_message',
      ];
      $oldMetadata = array_diff_key($metadata, array_flip(['revision_user', 'revision_log_message']));
      if ($current->getRevisionMetadataKeys() != $metadata
        || ($installed->getRevisionMetadataKeys() != $metadata && $installed->getRevisionMetadataKeys() != $oldMetadata)) {
        throw new UpdateException('Unreviewed native pipeline revision metadata.');
      }
      $definitions = $this->fields->getFieldStorageDefinitions($type);
      $missing = [];
      foreach (NativePipelineFields::additions($type) as $name => $expected) {
        if (!isset($definitions[$name]) || !$this->sameStorage($definitions[$name], $expected)) {
          throw new UpdateException('Unreviewed current pipeline field definition: ' . $name);
        }
        $field = $this->updates->getFieldStorageDefinition($name, $type);
        if ($field !== NULL && !$this->sameStorage($field, $expected)) {
          throw new UpdateException('Unreviewed installed pipeline field definition: ' . $name);
        }
        if ($field === NULL) {
          $missing[$name] = $expected;
        }
      }
      $plans[$type] = [$current, $missing];
    }
    // No write occurs above: drift in either entity refuses the whole plan.
    foreach ($plans as $type => [$entity, $missing]) {
      foreach ($missing as $name => $field) {
        $this->updates->installFieldStorageDefinition($name, $type, 'agency_commercial', $field);
      }
      $this->updates->updateEntityType($entity);
    }
  }

  /**
   * Ignores labels while refusing changes to storage ownership or shape.
   */
  private function sameStorage(FieldStorageDefinitionInterface $actual, FieldStorageDefinitionInterface $expected): bool {
    return $actual instanceof FieldDefinitionInterface
      && $actual->getProvider() === 'agency_commercial'
      && $actual->getType() === $expected->getType()
      && $actual->getSettings() === $expected->getSettings()
      && $actual->getCardinality() === $expected->getCardinality()
      && $actual->isRevisionable() === $expected->isRevisionable()
      && $actual->isTranslatable() === $expected->isTranslatable()
      && !$actual->hasCustomStorage() && !$actual->isComputed();
  }

}
