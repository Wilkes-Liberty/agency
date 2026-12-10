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
 *   id = "agency_time_session",
 *   label = @Translation("Private time session"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_time_session",
 *   revision_table = "agency_time_session_revision",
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
  id: 'agency_time_session',
  label: new TranslatableMarkup('Private time session'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_time_session',
  revision_table: 'agency_time_session_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class TimeSession extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'assignment_uuid' => ['uuid', TRUE, NULL],
    'person_uuid' => ['uuid', TRUE, NULL],
    'status' => ['string', TRUE, 32],
    'started_at' => ['timestamp', TRUE, NULL],
    'ended_at' => ['timestamp', FALSE, NULL],
    'entry_uuid' => ['uuid', FALSE, NULL],
    'entry_revision' => ['integer', FALSE, NULL],
    'timezone' => ['string', TRUE, 64],
    'stop_reason' => ['string', FALSE, 16],
  ];

  /**
   * Existing native timers used UTC; preserve that provenance on upgrade.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $timezone = $fields['timezone'];
    if (!$timezone instanceof BaseFieldDefinition) {
      throw new \LogicException('Timer timezone requires a stored base field.');
    }
    $timezone->setDefaultValue('UTC')->setInitialValue('UTC');
    return $fields;
  }

}
