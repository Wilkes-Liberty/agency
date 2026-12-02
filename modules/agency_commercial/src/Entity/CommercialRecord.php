<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Entity;

use Drupal\agency_commercial\NativePipelineFields;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\RevisionLogEntityTrait;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Shared opportunity and activity storage with explicit identity fields.
 */
abstract class CommercialRecord extends ContentEntityBase implements RevisionLogInterface {

  use RevisionLogEntityTrait;

  /**
   * Scalar fields declared by each record, keyed by name.
   */
  protected const FIELDS = [];

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   */
  public const MARKINGS = [];

  /**
   * Identifier fields kept for ID-preserving copy that the ontology omits.
   */
  public const IDENTITY_FIELDS = [
    'owner_uid' => 'personal',
    'revision_created' => 'internal',
  ];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'));
    $fields['owner_uid'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Owner'));
    foreach (static::FIELDS as $name => $type) {
      $field = BaseFieldDefinition::create(self::storageType($type))
        ->setLabel(ucfirst(str_replace('_', ' ', $name)));
      if ($type === 'string') {
        $field->setSetting('max_length', 255);
      }
      if ($type === 'uuid_string') {
        $field->setSetting('max_length', 36);
      }
      $fields[$name] = $field;
    }
    if ($entity_type->isRevisionable()) {
      $fields['revision_created'] = BaseFieldDefinition::create('timestamp')
        ->setLabel(t('Revision time'))
        ->setRevisionable(TRUE);
      foreach (array_diff(array_keys($fields), ['id', 'uuid', 'revision_id']) as $name) {
        if ($fields[$name] instanceof BaseFieldDefinition) {
          $fields[$name]->setRevisionable(TRUE);
        }
      }
    }
    return $fields + NativePipelineFields::additions($entity_type->id());
  }

  /**
   * Native ordinary saves require the exact command's business permit.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    \Drupal::service('agency_commercial.pipeline_write_guard')->assertWriting($this);
  }

  /**
   * Maps ontology UUID properties onto string storage.
   */
  private static function storageType(string $type): string {
    return $type === 'uuid_string' ? 'string' : $type;
  }

}
