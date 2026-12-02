<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\CommercialRecord;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Additional private native values, with no inferred history or provider owner.
 *
 * Existing stage, kind and owner_uid retain their storage contracts. Activity
 * owns summary/time capacity separately. Writers reconcile identities before use.
 */
final class NativePipelineFields {

  /**
   * Returns optional revisioned additions without backfill defaults.
   *
   * Dates retain the source varchar(20) capacity. Their semantic contracts are
   * UTC datetime for next_action_at and calendar date for expected_close_date;
   * qualification and business writers must reject unsupported values.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   Fields keyed by their native names.
   */
  public static function additions(string $type): array {
    if (!in_array($type, ['agency_opportunity', 'agency_activity'], TRUE)) {
      throw new \InvalidArgumentException('Unknown native pipeline type.');
    }
    $fields = [
      'tenant_uuid' => self::uuid('Tenant identity'),
      'owner_uuid' => self::uuid('Owner identity'),
      'revision_user' => self::user('Revision author'),
      'revision_user_uuid' => self::uuid('Revision author identity'),
      'revision_log_message' => self::field('string_long', 'Revision log message'),
    ];
    if ($type === 'agency_opportunity') {
      $fields += [
        'organization_name' => self::field('string', 'Organization name'),
        'source' => self::field('string', 'Source'),
        'next_action' => self::field('string', 'Next action'),
        'next_action_at' => self::field('string', 'Next action UTC datetime')->setSetting('max_length', 20),
        'expected_close_date' => self::field('string', 'Expected close calendar date')->setSetting('max_length', 20),
        'external_keys' => self::field('string', 'External references')->setSetting('max_length', 64)->setCardinality(-1),
        'reference_path' => self::field('string', 'Reference path')->setSetting('max_length', 512),
        'won_client' => self::user('Client'),
        'won_client_uuid' => self::uuid('Client identity'),
        'document' => self::field('agency_provider_reference', 'Independent document'),
        'document_revision' => self::field('integer', 'Approved document revision'),
        'outcome_reason' => self::field('string_long', 'Outcome reason'),
        'previous_opportunity' => self::field('entity_reference', 'Previous opportunity')->setSetting('target_type', 'agency_opportunity'),
        'previous_opportunity_uuid' => self::uuid('Previous opportunity identity'),
        'first_touch' => self::attribution('First touch'),
        'converting_touch' => self::attribution('Converting touch'),
        'content_context' => self::attribution('Content context'),
        'originating_content' => self::field('agency_provider_reference', 'Independent originating content')->setReadOnly(TRUE),
      ];
    }
    else {
      $fields += [
        'opportunity_id' => self::field('integer', 'Opportunity locator'),
        'client_user' => self::user('Client'),
        'client_user_uuid' => self::uuid('Client identity'),
        'created_by' => self::user('Recorded by'),
        'created_by_uuid' => self::uuid('Recorder identity'),
        'external_reference' => self::field('string', 'External reference'),
        'idempotency_key' => self::field('string', 'Request reference')->setSetting('max_length', 128),
        'intake_touch' => self::attribution('Intake touch'),
        'content_context' => self::attribution('Content context'),
      ];
    }
    return $fields;
  }

  /**
   * Explicit protection for the additions; locators grant no access.
   */
  public static function markings(string $type): array {
    $fields = array_fill_keys(array_keys(self::additions($type)), 'confidential');
    foreach ([
      'tenant_uuid', 'next_action_at', 'expected_close_date',
      'previous_opportunity', 'previous_opportunity_uuid', 'opportunity_id',
    ] as $name) {
      if (isset($fields[$name])) {
        $fields[$name] = 'internal';
      }
    }
    foreach ([
      'owner_uuid', 'revision_user', 'revision_user_uuid', 'organization_name',
      'won_client', 'won_client_uuid', 'client_user', 'client_user_uuid',
      'created_by', 'created_by_uuid',
    ] as $name) {
      if (isset($fields[$name])) {
        $fields[$name] = 'personal';
      }
    }
    $base = $type === 'agency_opportunity' ? Opportunity::MARKINGS : Activity::MARKINGS;
    return $fields + $base + CommercialRecord::IDENTITY_FIELDS + ['revision_default' => 'internal'];
  }

  /**
   * Uses core storage primitives without installing presentation modules.
   */
  private static function field(string $type, string $label): BaseFieldDefinition {
    return BaseFieldDefinition::create($type)->setLabel($label)->setRevisionable(TRUE);
  }

  /**
   * Keeps optional identity bindings empty until explicitly verified.
   */
  private static function uuid(string $label): BaseFieldDefinition {
    return self::field('string', $label)->setSetting('max_length', 36)
      ->addPropertyConstraints('value', ['Uuid' => []]);
  }

  /**
   * User identity remains separate from commercial ownership or access.
   */
  private static function user(string $label): BaseFieldDefinition {
    return self::field('entity_reference', $label)->setSetting('target_type', 'user');
  }

  /**
   * Stored provenance has no ordinary editable form surface.
   */
  private static function attribution(string $label): BaseFieldDefinition {
    return self::field('string_long', $label)->setReadOnly(TRUE);
  }

}
