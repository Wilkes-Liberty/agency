<?php

declare(strict_types=1);

namespace Drupal\agency_pipeline_source_test;

use Drupal\agency_commercial\PipelineFieldDefinitions;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Independent stored source values using the portable field definitions.
 */
final class SourceRecord extends RevisionableContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created');
    $fields['changed'] = BaseFieldDefinition::create('changed')->setRevisionable(TRUE);
    if ($entity_type->id() === 'crm_contact') {
      return $fields;
    }
    $values = $entity_type->id() === 'crm_opportunity'
      ? PipelineFieldDefinitions::opportunity('crm_contact', 'crm_opportunity', 'user', 'user')
      : PipelineFieldDefinitions::activity('crm_opportunity');
    $aliases = [
      'external_keys' => 'jira_keys',
      'reference_path' => 'vault_path',
      'document' => 'sow_document',
      'document_revision' => 'sow_revision',
    ];
    foreach ($values as $name => $field) {
      $fields[$aliases[$name] ?? $name] = $field;
    }
    return $fields;
  }

}
