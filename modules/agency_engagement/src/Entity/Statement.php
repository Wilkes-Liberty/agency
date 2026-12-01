<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_statement",
 *   label = @Translation("Issued time statement"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_statement",
 *   revision_table = "agency_statement_revision",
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
  id: 'agency_statement',
  label: new TranslatableMarkup('Issued time statement'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_statement',
  revision_table: 'agency_statement_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class Statement extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'organization_uuid' => ['uuid', TRUE, NULL],
    'status' => ['string', TRUE, 32],
    'body' => ['string_long', TRUE, NULL],
    'entry_revisions' => ['string_long', TRUE, NULL],
    'engagement_uuids' => ['string_long', TRUE, NULL],
  ];

}
