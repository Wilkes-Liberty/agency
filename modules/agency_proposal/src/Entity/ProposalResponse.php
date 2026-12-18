<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores a response draft. Every draft and the submission append a revision.
 *
 * Drupal 10 uses the annotation; Drupal 11 uses the attribute below.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_proposal_response",
 *   label = @Translation("Proposal response"),
 *   handlers = {
 *     "access" = "Drupal\agency_proposal\Access\DenyAccess",
 *     "storage" = "Drupal\agency_proposal\Storage\AppendOnlyStorage"
 *   },
 *   base_table = "agency_proposal_response",
 *   revision_table = "agency_proposal_response_revision",
 *   entity_keys = {"id" = "id", "uuid" = "uuid", "revision" = "revision_id"},
 *   revision_metadata_keys = {
 *     "revision_created" = "revision_created",
 *     "revision_user" = "revision_user",
 *     "revision_log_message" = "revision_log_message"
 *   },
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_proposal_response',
  label: new TranslatableMarkup('Proposal response'),
  handlers: [
    'access' => 'Drupal\\agency_proposal\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_proposal\\Storage\\AppendOnlyStorage',
  ],
  base_table: 'agency_proposal_response',
  revision_table: 'agency_proposal_response_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_created' => 'revision_created',
    'revision_user' => 'revision_user',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class ProposalResponse extends ProposalRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'solicitation_uuid' => 'uuid_string',
    'solicitation_revision_id' => 'integer',
    'author_uid' => 'user',
    'content_reference' => 'uuid_string',
    'status' => 'list:draft,submitted',
    'revision_user' => 'user',
    'revision_log_message' => 'string_long',
  ];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'revision_id' => 'internal',
    'solicitation_uuid' => 'internal',
    'solicitation_revision_id' => 'internal',
    'author_uid' => 'internal',
    'content_reference' => 'confidential',
    'status' => 'internal',
    'revision_user' => 'internal',
    'revision_created' => 'internal',
    'revision_log_message' => 'confidential',
  ];

}
