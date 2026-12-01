<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_time_entry",
 *   label = @Translation("Private time entry"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_time_entry",
 *   revision_table = "agency_time_entry_revision",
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
  id: 'agency_time_entry',
  label: new TranslatableMarkup('Private time entry'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_time_entry',
  revision_table: 'agency_time_entry_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class TimeEntry extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'assignment_uuid' => ['uuid', TRUE, NULL],
    'person_uuid' => ['uuid', TRUE, NULL],
    'status' => ['string', TRUE, 32],
    'seconds' => ['integer', TRUE, NULL],
    'billable' => ['boolean', TRUE, NULL],
    'entry_date' => ['string', TRUE, 10],
    'timezone' => ['string', TRUE, 64],
    'input_mode' => ['string', TRUE, 16],
    'started_at' => ['string', FALSE, 20],
    'ended_at' => ['string', FALSE, 20],
    'note' => ['string_long', FALSE, NULL],
    'public_summary' => ['string_long', FALSE, NULL],
    'task_label' => ['string', FALSE, 255],
  ];

}
