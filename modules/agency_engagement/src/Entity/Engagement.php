<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_engagement",
 *   label = @Translation("Private engagement"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_engagement",
 *   revision_table = "agency_engagement_revision",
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
  id: 'agency_engagement',
  label: new TranslatableMarkup('Private engagement'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_engagement',
  revision_table: 'agency_engagement_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class Engagement extends TimeRecord {

  public const COMMERCIAL_DEFAULTS = [
    'commercial_kind' => 'internal',
    'commercial_state' => 'open',
    'default_billable' => FALSE,
  ];

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'organization_uuid' => ['uuid', FALSE, NULL],
    'status' => ['string', TRUE, 32],
    'title' => ['string', TRUE, 255],
    'commercial_kind' => ['string', TRUE, 32],
    'commercial_state' => ['string', TRUE, 32],
    'default_billable' => ['boolean', TRUE, NULL],
  ];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    foreach (self::COMMERCIAL_DEFAULTS as $name => $value) {
      $definition = $fields[$name] ?? NULL;
      if (!$definition instanceof BaseFieldDefinition) {
        throw new \LogicException('Commercial terms require stored engagement base fields.');
      }
      $definition->setDefaultValue($value)->setInitialValue($value);
    }
    return $fields;
  }

}
