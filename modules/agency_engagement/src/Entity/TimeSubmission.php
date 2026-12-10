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
 *   id = "agency_time_submission",
 *   label = @Translation("Private time submission"),
 *   handlers = {
 *     "access" = "Drupal\agency_engagement\Access\TimeAccess",
 *     "storage" = "Drupal\agency_engagement\Storage\TimeStorage"
 *   },
 *   base_table = "agency_time_submission",
 *   revision_table = "agency_time_submission_revision",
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
  id: 'agency_time_submission',
  label: new TranslatableMarkup('Private time submission'),
  handlers: [
    'access' => 'Drupal\\agency_engagement\\Access\\TimeAccess',
    'storage' => 'Drupal\\agency_engagement\\Storage\\TimeStorage',
  ],
  base_table: 'agency_time_submission',
  revision_table: 'agency_time_submission_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class TimeSubmission extends TimeRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'assignment_uuid' => ['uuid', TRUE, NULL],
    'person_uuid' => ['uuid', TRUE, NULL],
    'status' => ['string', TRUE, 32],
    'period_basis' => ['string', TRUE, 16],
    'week_start' => ['string', FALSE, 10],
    'return_reason' => ['string_long', FALSE, NULL],
    'period_start' => ['timestamp', TRUE, NULL],
    'period_end' => ['timestamp', TRUE, NULL],
    'entry_revisions' => ['string_long', TRUE, NULL],
    'reviewer_uuid' => ['uuid', FALSE, NULL],
    'reviewed_at' => ['timestamp', FALSE, NULL],
  ];

  /**
   * Historical submissions retain their original instant-based contract.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $basis = $fields['period_basis'];
    if (!$basis instanceof BaseFieldDefinition) {
      throw new \LogicException('Submission period basis requires a stored base field.');
    }
    $basis->setDefaultValue('instant')->setInitialValue('instant');
    return $fields;
  }

}
