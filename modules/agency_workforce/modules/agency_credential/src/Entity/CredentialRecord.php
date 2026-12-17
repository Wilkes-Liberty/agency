<?php

declare(strict_types=1);

namespace Drupal\agency_credential\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Shared credential storage with explicit identity fields.
 */
abstract class CredentialRecord extends ContentEntityBase {

  /**
   * Stored fields keyed by name, valued by Drupal field type.
   *
   * The value 'uuid' stores an opaque UUID string; 'entity_reference:TYPE'
   * references an entity of TYPE.
   *
   * @var array<string, string>
   */
  protected const FIELDS = [];

  /**
   * Closed lifecycle values for list fields, keyed by field name.
   *
   * Only the typed actions change these values. The list is the ontology's
   * state set, not site configuration.
   *
   * @var array<string, list<string>>
   */
  public const STATES = [];

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   *
   * @var array<string, string>
   */
  public const MARKINGS = [];

  /**
   * Identifier fields kept for ID-preserving copy that the ontology omits.
   *
   * @var array<string, string>
   */
  public const IDENTITY_FIELDS = [];

  /**
   * Drupal field types for the identity fields, keyed by name.
   *
   * @var array<string, string>
   */
  protected const IDENTITY_STORAGE = [];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(
    EntityTypeInterface $entity_type,
  ): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    foreach (static::FIELDS + static::IDENTITY_STORAGE as $name => $type) {
      $fields[$name] = self::definition($name, $type);
    }
    if ($entity_type->isRevisionable()) {
      $skip = ['id', 'uuid', 'revision_id'];
      foreach (array_diff(array_keys($fields), $skip) as $name) {
        if ($fields[$name] instanceof BaseFieldDefinition) {
          $fields[$name]->setRevisionable(TRUE);
        }
      }
    }
    return $fields;
  }

  /**
   * Returns a scalar field value as a string.
   */
  public function scalar(string $field): string {
    return (string) $this->get($field)->value;
  }

  /**
   * Returns an integer field value; empty values read as zero.
   */
  public function integer(string $field): int {
    $item = $this->get($field)->first();
    if ($item === NULL) {
      return 0;
    }
    return (int) $item->getValue()[$item->mainPropertyName()];
  }

  /**
   * Builds one base field from its declared type.
   */
  private static function definition(
    string $name,
    string $type,
  ): BaseFieldDefinition {
    $label = ucfirst(str_replace('_', ' ', $name));
    if (isset(static::STATES[$name])) {
      return BaseFieldDefinition::create('list_string')
        ->setLabel($label)
        ->setSetting('allowed_values', array_combine(static::STATES[$name], static::STATES[$name]));
    }
    if (str_starts_with($type, 'entity_reference:')) {
      return BaseFieldDefinition::create('entity_reference')
        ->setLabel($label)
        ->setSetting('target_type', substr($type, 17));
    }
    $storage = $type === 'uuid' ? 'string' : $type;
    $field = BaseFieldDefinition::create($storage)->setLabel($label);
    if ($storage === 'string') {
      $field->setSetting('max_length', $type === 'uuid' ? 36 : 255);
    }
    return $field;
  }

}
