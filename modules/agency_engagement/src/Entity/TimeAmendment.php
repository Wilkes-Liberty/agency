<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_time_amendment",
 *   label = @Translation("Private time amendment"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_time_amendment",
 *   revision_table = "agency_time_amendment_revision",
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
  id: 'agency_time_amendment',
  label: new TranslatableMarkup('Private time amendment'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_time_amendment',
  revision_table: 'agency_time_amendment_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class TimeAmendment extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'assignment_uuid' => ['uuid', TRUE, NULL],
    'person_uuid' => ['uuid', TRUE, NULL],
    'entry_uuid' => ['uuid', TRUE, NULL],
    'source_revision' => ['integer', TRUE, NULL],
    'status' => ['string', TRUE, 32],
    'proposed_values' => ['string_long', TRUE, NULL],
    'reason' => ['string_long', TRUE, NULL],
    'review_reason' => ['string_long', FALSE, NULL],
    'reviewer_uuid' => ['uuid', FALSE, NULL],
    'reviewed_at' => ['timestamp', FALSE, NULL],
    'entry_revision' => ['integer', FALSE, NULL],
  ];

}
