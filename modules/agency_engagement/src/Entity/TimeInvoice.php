<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_time_invoice",
 *   label = @Translation("Immutable time invoice draft"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_time_invoice",
 *   revision_table = "agency_time_invoice_revision",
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
  id: 'agency_time_invoice',
  label: new TranslatableMarkup('Immutable time invoice draft'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_time_invoice',
  revision_table: 'agency_time_invoice_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class TimeInvoice extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'status' => ['string', TRUE, 32],
    'organization_uuid' => ['uuid', TRUE, NULL],
    'engagement_uuid' => ['uuid', TRUE, NULL],
    'engagement_revision' => ['integer', TRUE, NULL],
    'body' => ['string_long', TRUE, NULL],
    'entry_revisions' => ['string_long', TRUE, NULL],
    'supersedes_uuid' => ['uuid', FALSE, NULL],
  ];

}
