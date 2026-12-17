<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores a solicitation. Every amendment and decision appends a revision.
 *
 * Drupal 10 uses the annotation; Drupal 11 uses the attribute below.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_solicitation",
 *   label = @Translation("Solicitation"),
 *   handlers = {
 *     "access" = "Drupal\agency_proposal\Access\DenyAccess",
 *     "storage" = "Drupal\agency_proposal\Storage\AppendOnlyStorage"
 *   },
 *   base_table = "agency_solicitation",
 *   revision_table = "agency_solicitation_revision",
 *   entity_keys = {"id" = "id", "uuid" = "uuid", "revision" = "revision_id"},
 *   revision_metadata_keys = {
 *     "revision_created" = "revision_created",
 *     "revision_user" = "revision_user"
 *   },
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_solicitation',
  label: new TranslatableMarkup('Solicitation'),
  handlers: [
    'access' => 'Drupal\\agency_proposal\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_proposal\\Storage\\AppendOnlyStorage',
  ],
  base_table: 'agency_solicitation',
  revision_table: 'agency_solicitation_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_created' => 'revision_created',
    'revision_user' => 'revision_user',
  ],
  internal: TRUE,
)]
final class Solicitation extends ProposalRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'title' => 'string',
    'issuer' => 'string',
    'reference_number' => 'string',
    'source_document_reference' => 'uuid_string',
    'source_document_digest' => 'string',
    'response_deadline' => 'timestamp',
    'questions_deadline' => 'timestamp',
    'bid_decision' => 'list:pursue,decline',
    'bid_decision_reason' => 'string_long',
    'status' => 'list:open,pursuing,declined',
    'revision_user' => 'user',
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
    'title' => 'internal',
    'issuer' => 'internal',
    'reference_number' => 'internal',
    'source_document_reference' => 'confidential',
    'source_document_digest' => 'internal',
    'response_deadline' => 'internal',
    'questions_deadline' => 'internal',
    'bid_decision' => 'internal',
    'bid_decision_reason' => 'confidential',
    'status' => 'internal',
    'revision_user' => 'internal',
    'revision_created' => 'internal',
  ];

}
