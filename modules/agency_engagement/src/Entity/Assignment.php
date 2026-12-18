<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_assignment",
 *   label = @Translation("Private assignment"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_assignment",
 *   revision_table = "agency_assignment_revision",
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
  id: 'agency_assignment',
  label: new TranslatableMarkup('Private assignment'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_assignment',
  revision_table: 'agency_assignment_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class Assignment extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'engagement_uuid' => ['uuid', TRUE, NULL],
    'person_uuid' => ['uuid', TRUE, NULL],
    'capability' => ['string', TRUE, 32],
    'status' => ['string', TRUE, 32],
    'authority_provenance' => ['string_long', FALSE, NULL],
  ];

  /**
   * Field listing the credential kinds the assignment requires.
   */
  public const REQUIREMENTS = 'required_credential_kinds';

  /**
   * Shipped vocabulary of credential kinds; sites add the terms.
   */
  public const KIND_VOCABULARY = 'agency_credential_kind';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    // An empty list means the assignment has no credential requirement.
    $fields[self::REQUIREMENTS] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Required credential kinds'))
      ->setSetting('target_type', 'taxonomy_term')
      ->setSetting('handler', 'default:taxonomy_term')
      ->setSetting('handler_settings', ['target_bundles' => [self::KIND_VOCABULARY => self::KIND_VOCABULARY]])
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setRevisionable(TRUE);
    return $fields;
  }

}
