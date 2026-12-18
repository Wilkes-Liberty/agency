<?php

declare(strict_types=1);

namespace Drupal\agency_availability\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Shared availability storage with explicit identity fields.
 */
abstract class AvailabilityRecord extends ContentEntityBase {

  /**
   * Scalar fields declared by each record, keyed by name.
   *
   * @var array<string, string>
   */
  protected const FIELDS = [];

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   *
   * @var array<string, string>
   */
  public const MARKINGS = [];

  /**
   * Ontology lifecycle states, the allowed values of the status field.
   *
   * Only the typed actions change status. Computed states such as expired
   * are allowed values for filters but are never written.
   *
   * @var list<string>
   */
  public const STATES = [];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(
    EntityTypeInterface $entity_type,
  ): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'));
    foreach (static::FIELDS as $name => $type) {
      $field = BaseFieldDefinition::create(match ($type) {
        'uuid_string' => 'string',
        'state' => 'list_string',
        default => $type,
      })->setLabel(ucfirst(str_replace('_', ' ', $name)));
      if ($type === 'state') {
        $field->setSetting(
          'allowed_values',
          array_combine(static::STATES, static::STATES),
        );
      }
      if ($type === 'string') {
        $field->setSetting('max_length', 255);
      }
      if ($type === 'uuid_string') {
        $field->setSetting('max_length', 36);
      }
      if ($type === 'decimal') {
        $field->setSetting('precision', 19);
        $field->setSetting('scale', 4);
      }
      if ($type === 'entity_reference') {
        $field->setSetting('target_type', 'user');
      }
      $fields[$name] = $field;
    }
    return $fields;
  }

  /**
   * Returns a stored scalar as a string.
   */
  public function scalar(string $field): string {
    return (string) $this->get($field)->value;
  }

}
