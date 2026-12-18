<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores one immutable requirement of exactly one solicitation revision.
 *
 * Drupal 10 uses the annotation; Drupal 11 uses the attribute below.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_compliance_requirement",
 *   label = @Translation("Compliance requirement"),
 *   handlers = {
 *     "access" = "Drupal\agency_proposal\Access\DenyAccess",
 *     "storage" = "Drupal\agency_proposal\Storage\AppendOnlyStorage"
 *   },
 *   base_table = "agency_compliance_requirement",
 *   entity_keys = {"id" = "id", "uuid" = "uuid"},
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_compliance_requirement',
  label: new TranslatableMarkup('Compliance requirement'),
  handlers: [
    'access' => 'Drupal\\agency_proposal\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_proposal\\Storage\\AppendOnlyStorage',
  ],
  base_table: 'agency_compliance_requirement',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  internal: TRUE,
)]
final class ComplianceRequirement extends ProposalRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'solicitation_uuid' => 'uuid_string',
    'solicitation_revision_id' => 'integer',
    'requirement' => 'string_long',
    'mandatory' => 'boolean',
    'source_section' => 'string',
    'category' => 'term:agency_requirement_category',
  ];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'solicitation_uuid' => 'internal',
    'solicitation_revision_id' => 'internal',
    'requirement' => 'internal',
    'mandatory' => 'internal',
    'source_section' => 'internal',
    'category' => 'internal',
  ];

}
