<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores an immutable submission pinned to one response revision and digest.
 *
 * Drupal 10 uses the annotation; Drupal 11 uses the attribute below.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_proposal_submission",
 *   label = @Translation("Proposal submission"),
 *   handlers = {
 *     "access" = "Drupal\agency_proposal\Access\DenyAccess",
 *     "storage" = "Drupal\agency_proposal\Storage\AppendOnlyStorage"
 *   },
 *   base_table = "agency_proposal_submission",
 *   entity_keys = {"id" = "id", "uuid" = "uuid"},
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_proposal_submission',
  label: new TranslatableMarkup('Proposal submission'),
  handlers: [
    'access' => 'Drupal\\agency_proposal\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_proposal\\Storage\\AppendOnlyStorage',
  ],
  base_table: 'agency_proposal_submission',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  internal: TRUE,
)]
final class ProposalSubmission extends ProposalRecord {

  /**
   * {@inheritdoc}
   */
  protected const CHANGED = FALSE;

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'response_uuid' => 'uuid_string',
    'response_revision_id' => 'integer',
    'response_digest' => 'string',
    'channel' => 'term:agency_submission_channel',
    'submitted_at' => 'timestamp',
    'delivered_at' => 'timestamp',
    'receipt_reference' => 'uuid_string',
    'late_reason' => 'string_long',
  ];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'response_uuid' => 'internal',
    'response_revision_id' => 'internal',
    'response_digest' => 'internal',
    'channel' => 'internal',
    'submitted_at' => 'internal',
    'delivered_at' => 'internal',
    'receipt_reference' => 'confidential',
    'late_reason' => 'confidential',
  ];

}
