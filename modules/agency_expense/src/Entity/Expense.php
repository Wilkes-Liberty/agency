<?php

declare(strict_types=1);

namespace Drupal\agency_expense\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores an expense with no direct entity access.
 *
 * Drupal 10 uses the annotation; Drupal 11 uses the attribute below.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_expense",
 *   label = @Translation("Expense"),
 *   handlers = {
 *     "access" = "Drupal\agency_expense\Access\DenyAccess",
 *     "storage" = "Drupal\agency_expense\Storage\IdentityPreservingStorage"
 *   },
 *   base_table = "agency_expense",
 *   revision_table = "agency_expense_revision",
 *   entity_keys = {"id" = "id", "uuid" = "uuid", "revision" = "revision_id"},
 *   revision_metadata_keys = {"revision_created" = "revision_created"},
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_expense',
  label: new TranslatableMarkup('Expense'),
  handlers: [
    'access' => 'Drupal\\agency_expense\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_expense\\Storage\\IdentityPreservingStorage',
  ],
  base_table: 'agency_expense',
  revision_table: 'agency_expense_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: ['revision_created' => 'revision_created'],
  internal: TRUE,
)]
final class Expense extends ExpenseRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'assignment_uuid' => 'uuid_string',
    'amount' => 'decimal',
    'receipt_reference' => 'uuid_string',
    'reviewer_uid' => 'integer',
    'rejection_reason' => 'string_long',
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
    'assignment_uuid' => 'internal',
    'amount' => 'financial',
    'status' => 'internal',
    'receipt_reference' => 'confidential',
    'category' => 'internal',
    'reviewer_uid' => 'internal',
    'rejection_reason' => 'confidential',
  ];

  /**
   * Closed lifecycle states. Only the typed actions change them.
   */
  public const STATES = [
    'drafted' => 'Drafted',
    'submitted' => 'Submitted',
    'approved' => 'Approved',
    'rejected' => 'Rejected',
    'reimbursement_requested' => 'Reimbursement requested',
    'reimbursed' => 'Reimbursed',
  ];

  /**
   * Category vocabulary; terms are installation configuration.
   */
  public const CATEGORY_VOCABULARY = 'agency_expense_category';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(
    EntityTypeInterface $entity_type,
  ): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', self::STATES)
      ->setRevisionable(TRUE);
    $fields['category'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Category'))
      ->setSetting('target_type', 'taxonomy_term')
      ->setSetting('handler', 'default:taxonomy_term')
      ->setSetting('handler_settings', [
        'target_bundles' => [
          self::CATEGORY_VOCABULARY => self::CATEGORY_VOCABULARY,
        ],
      ])
      ->setRevisionable(TRUE);
    return $fields;
  }

}
