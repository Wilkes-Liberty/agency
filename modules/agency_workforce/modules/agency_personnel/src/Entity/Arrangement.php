<?php

declare(strict_types=1);

namespace Drupal\agency_personnel\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Effective-dated employment or consulting facts; every change is a revision.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_arrangement",
 *   label = @Translation("Arrangement"),
 *   handlers = {
 *     "access" = "Drupal\agency_personnel\Access\DenyAccess"
 *   },
 *   base_table = "agency_arrangement",
 *   revision_table = "agency_arrangement_revision",
 *   entity_keys = {"id" = "id", "uuid" = "uuid", "revision" = "revision_id"},
 *   revision_metadata_keys = {
 *     "revision_user" = "revision_user",
 *     "revision_created" = "revision_created",
 *     "revision_log_message" = "revision_log_message"
 *   },
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_arrangement',
  label: new TranslatableMarkup('Arrangement'),
  handlers: [
    'access' => 'Drupal\\agency_personnel\\Access\\DenyAccess',
  ],
  base_table: 'agency_arrangement',
  revision_table: 'agency_arrangement_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class Arrangement extends RevisionableContentEntityBase {

  /**
   * Arrangement kinds. A closed set; actions depend on it.
   */
  public const KINDS = ['employee', 'consultant'];

  /**
   * Lifecycle states declared by the ontology.
   */
  public const STATES = ['draft', 'reviewed', 'ended'];

  /**
   * Facts that carry an effective-dated source.
   */
  public const FACTS = [
    'kind',
    'effective_from',
    'effective_until',
    'owner_uid',
    'agreement_uuid',
  ];

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'revision_id' => 'internal',
    'person_uuid' => 'internal',
    'kind' => 'confidential',
    'effective_from' => 'confidential',
    'effective_until' => 'confidential',
    'owner_uid' => 'internal',
    'agreement_uuid' => 'internal',
    'fact_sources' => 'confidential',
    'classification_conclusion' => 'confidential',
    'classification_reviewer_uid' => 'internal',
    'classification_reviewed_at' => 'internal',
    'correction_uuid' => 'internal',
    'status' => 'internal',
    'revision_user' => 'internal',
    'revision_created' => 'internal',
    'revision_log_message' => 'confidential',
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
    foreach (['person_uuid', 'agreement_uuid', 'correction_uuid'] as $name) {
      $fields[$name] = BaseFieldDefinition::create('string')
        ->setLabel(ucfirst(str_replace('_', ' ', $name)))
        ->setSetting('max_length', 36);
    }
    // Closed sets are list fields so Views and filters can use them. Only
    // the typed actions in ArrangementCommands change them.
    $lists = [
      'kind' => self::KINDS,
      'classification_conclusion' => self::KINDS,
      'status' => self::STATES,
    ];
    foreach ($lists as $name => $allowed) {
      $fields[$name] = BaseFieldDefinition::create('list_string')
        ->setLabel(ucfirst(str_replace('_', ' ', $name)))
        ->setSetting('allowed_values', array_combine($allowed, $allowed));
    }
    foreach (['effective_from', 'effective_until', 'classification_reviewed_at'] as $name) {
      $fields[$name] = BaseFieldDefinition::create('timestamp')
        ->setLabel(ucfirst(str_replace('_', ' ', $name)));
    }
    foreach (['owner_uid', 'classification_reviewer_uid'] as $name) {
      $fields[$name] = BaseFieldDefinition::create('entity_reference')
        ->setLabel(ucfirst(str_replace('_', ' ', $name)))
        ->setSetting('target_type', 'user');
    }
    // Ontology type json: a bounded JSON map of fact name to its source.
    $fields['fact_sources'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Fact sources'));
    foreach (array_keys($fields) as $name) {
      if (!in_array($name, ['id', 'uuid', 'revision_id'], TRUE)
        && $fields[$name] instanceof BaseFieldDefinition) {
        $fields[$name]->setRevisionable(TRUE);
      }
    }
    return $fields;
  }

  /**
   * Decodes the stored fact sources.
   *
   * @return array<string, array{kind: string, reference?: string}>
   *   Sources keyed by fact name.
   */
  public function factSources(): array {
    $raw = (string) $this->get('fact_sources')->value;
    $decoded = $raw === '' ? [] : json_decode($raw, TRUE, 8, JSON_THROW_ON_ERROR);
    return is_array($decoded) ? $decoded : [];
  }

}
