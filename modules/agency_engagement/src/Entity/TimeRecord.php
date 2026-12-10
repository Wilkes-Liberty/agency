<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\agency_engagement\Migration\TimeHistoryImporter;
use Drupal\agency_engagement\Storage\TimeStorage;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Private native records; references and generic entity APIs confer no access.
 */
abstract class TimeRecord extends RevisionableContentEntityBase {

  /**
   * Typed fields, requiredness and maximum length for this native record.
   */
  protected const FIELDS = [];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')->setLabel(t('Changed'))->setRevisionable(TRUE);
    $fields['tenant_uuid'] = BaseFieldDefinition::create('string')->setLabel(t('Tenant'))->setSetting('max_length', 36)->setRequired(TRUE)->setRevisionable(TRUE)->addPropertyConstraints('value', ['Uuid' => []]);
    foreach (static::FIELDS as $name => [$type, $required, $length]) {
      // UUID links are not entity UUID fields: those enforce global uniqueness.
      $field = BaseFieldDefinition::create($type === 'uuid' ? 'string' : $type)
        ->setLabel(ucfirst(str_replace('_', ' ', $name)))
        ->setRequired($required)->setRevisionable(TRUE);
      if ($type === 'uuid') {
        $field->setSetting('max_length', 36)->addPropertyConstraints('value', ['Uuid' => []]);
      }
      if ($length !== NULL) {
        $field->setSetting('max_length', $length);
      }
      $fields[$name] = $field;
    }
    return $fields;
  }

  /**
   * Every save requires the command service's exact in-flight object.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    if (!$storage instanceof TimeStorage || !TimeHistoryImporter::permits($storage->importConnection(), $this)) {
      \Drupal::service('agency_engagement.time')->assertWriting($this);
    }
  }

  /**
   * Retention requires an independently qualified explicit command.
   */
  public static function preDelete(EntityStorageInterface $storage, array $entities): void {
    throw new \LogicException('Agency time retention is not available.');
  }

}
