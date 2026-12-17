<?php

declare(strict_types=1);

namespace Drupal\agency\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A subject's request to correct one revision of a record another module owns.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_correction_request",
 *   label = @Translation("Correction request"),
 *   handlers = {
 *     "access" = "Drupal\agency\Access\DenyAccess"
 *   },
 *   base_table = "agency_correction_request",
 *   entity_keys = {"id" = "id", "uuid" = "uuid"},
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_correction_request',
  label: new TranslatableMarkup('Correction request'),
  handlers: [
    'access' => 'Drupal\\agency\\Access\\DenyAccess',
  ],
  base_table: 'agency_correction_request',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  internal: TRUE,
)]
final class CorrectionRequest extends ContentEntityBase {

  /**
   * Scalar fields keyed by name, with their Drupal field type.
   */
  private const FIELDS = [
    'subject_person_uuid' => 'uuid_string',
    'target_entity_type' => 'string',
    'target_uuid' => 'uuid_string',
    'target_revision_id' => 'integer',
    'requested_change' => 'string_long',
    'outcome' => 'list_string',
    'outcome_reason' => 'string_long',
    'resolving_action' => 'string',
    'status' => 'list_string',
  ];

  /**
   * Allowed values for the closed list fields.
   */
  public const LISTS = [
    'outcome' => ['applied', 'declined'],
    'status' => ['submitted', 'applied', 'declined'],
  ];

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'subject_person_uuid' => 'internal',
    'target_entity_type' => 'internal',
    'target_uuid' => 'internal',
    'target_revision_id' => 'internal',
    'requested_change' => 'personal',
    'outcome' => 'internal',
    'outcome_reason' => 'confidential',
    'resolving_action' => 'internal',
    'status' => 'internal',
  ];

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
    foreach (self::FIELDS as $name => $type) {
      $field = BaseFieldDefinition::create($type === 'uuid_string' ? 'string' : $type)
        ->setLabel(ucfirst(str_replace('_', ' ', $name)));
      if ($type === 'string') {
        $field->setSetting('max_length', 128);
      }
      if ($type === 'list_string') {
        $allowed = self::LISTS[$name];
        $field->setSetting('allowed_values', array_combine($allowed, $allowed));
      }
      if ($type === 'uuid_string') {
        $field->setSetting('max_length', 36);
      }
      $fields[$name] = $field;
    }
    return $fields;
  }

}
