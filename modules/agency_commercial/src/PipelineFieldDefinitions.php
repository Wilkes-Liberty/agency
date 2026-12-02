<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Portable revisioned pipeline values without registering storage or access.
 */
final class PipelineFieldDefinitions {

  /**
   * Builds opportunity values with explicit consumer-owned reference targets.
   *
   * Identity/revision metadata belongs to the enclosing entity. Consumers keep
   * their external field names, labels and selection handlers at the boundary.
   * No amount, currency or forecast value is inferred from absent source data.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   Revisionable fields keyed by portable names.
   */
  public static function opportunity(string $contactTarget, string $opportunityTarget, string $documentTarget, string $contentTarget): array {
    $fields = [];
    $fields['title'] = self::field('string', new TranslatableMarkup('Opportunity'), TRUE);
    $fields['stage'] = self::field('list_string', new TranslatableMarkup('Stage'), TRUE)
      ->setDefaultValue('inbound')->setSetting('allowed_values', Vocabulary::options(Vocabulary::STAGES));
    $fields['contact'] = self::reference(new TranslatableMarkup('Contacts'), $contactTarget)->setCardinality(-1);
    $fields['organization_name'] = self::field('string', new TranslatableMarkup('Organization'));
    $fields['owner'] = self::reference(new TranslatableMarkup('Owner'), 'user', TRUE);
    $fields['source'] = self::field('list_string', new TranslatableMarkup('Source'), TRUE)
      ->setSetting('allowed_values', Vocabulary::options(Vocabulary::SOURCES));
    $fields['next_action'] = self::field('string', new TranslatableMarkup('Next action'));
    $fields['next_action_at'] = self::field('datetime', new TranslatableMarkup('Next action date'))->setSetting('datetime_type', 'datetime');
    $fields['expected_close_date'] = self::field('datetime', new TranslatableMarkup('Expected close date'))->setSetting('datetime_type', 'date');
    $fields['external_keys'] = self::field('string', new TranslatableMarkup('External references'))->setSetting('max_length', 64)->setCardinality(-1);
    $fields['reference_path'] = self::field('string', new TranslatableMarkup('Reference path'))->setSetting('max_length', 512);
    $fields['won_client'] = self::reference(new TranslatableMarkup('Client'), 'user');
    $fields['document'] = self::reference(new TranslatableMarkup('Signed statement of work'), $documentTarget);
    // The referenced document remains owned by its independent provider.
    $fields['document_revision'] = self::field('integer', new TranslatableMarkup('Approved document revision'));
    $fields['outcome_reason'] = self::field('string_long', new TranslatableMarkup('Outcome reason'))
      ->addPropertyConstraints('value', ['Length' => ['max' => 2000]]);
    $fields['previous_opportunity'] = self::reference(new TranslatableMarkup('Previous opportunity'), $opportunityTarget);
    $fields['first_touch'] = self::attribution(new TranslatableMarkup('First touch'));
    $fields['converting_touch'] = self::attribution(new TranslatableMarkup('Converting touch'));
    $fields['content_context'] = self::attribution(new TranslatableMarkup('Content context'));
    $fields['originating_content'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Originating content'))->setSetting('target_type', $contentTarget)
      ->setRevisionable(TRUE)->setReadOnly(TRUE);
    return $fields;
  }

  /**
   * Builds activity values without selecting a transport or public surface.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   Revisionable fields keyed by their stable names.
   */
  public static function activity(string $opportunityTarget): array {
    $fields = [];
    $fields['opportunity'] = self::reference(new TranslatableMarkup('Opportunity'), $opportunityTarget);
    $fields['client_user'] = self::reference(new TranslatableMarkup('Client'), 'user');
    $fields['type'] = self::field('list_string', new TranslatableMarkup('Activity type'), TRUE)
      ->setSetting('allowed_values', Vocabulary::options(Vocabulary::ACTIVITIES));
    $fields['summary'] = self::field('string_long', new TranslatableMarkup('Summary'), TRUE)
      ->addPropertyConstraints('value', ['Length' => ['max' => 2000]]);
    $fields['occurred_at'] = self::field('datetime', new TranslatableMarkup('Occurred at'), TRUE)->setSetting('datetime_type', 'datetime');
    $fields['created_by'] = self::reference(new TranslatableMarkup('Recorded by'), 'user', TRUE);
    $fields['external_reference'] = self::field('string', new TranslatableMarkup('External reference'));
    $fields['idempotency_key'] = self::field('string', new TranslatableMarkup('Request reference'))->setSetting('max_length', 128);
    $fields['intake_touch'] = self::attribution(new TranslatableMarkup('Intake touch'));
    $fields['content_context'] = self::attribution(new TranslatableMarkup('Content context'));
    return $fields;
  }

  /**
   * Keeps attribution immutable and free of an editable form widget.
   */
  private static function attribution(TranslatableMarkup $label): BaseFieldDefinition {
    return BaseFieldDefinition::create('string_long')->setLabel($label)->setRevisionable(TRUE)->setReadOnly(TRUE);
  }

  /**
   * References identify records; they never confer authorization.
   */
  private static function reference(TranslatableMarkup $label, string $target, bool $required = FALSE): BaseFieldDefinition {
    return self::field('entity_reference', $label, $required)->setSetting('target_type', $target);
  }

  /**
   * Preserves ordinary form presentation without a public display mode.
   */
  private static function field(string $type, TranslatableMarkup $label, bool $required = FALSE): BaseFieldDefinition {
    return BaseFieldDefinition::create($type)->setLabel($label)->setRequired($required)->setRevisionable(TRUE)
      ->setDisplayOptions('form', [
        'type' => match ($type) {
          'entity_reference' => 'entity_reference_autocomplete',
          'integer' => 'number',
          'list_string' => 'options_select',
          'datetime' => 'datetime_default',
          'string_long' => 'string_textarea',
          default => 'string_textfield',
        },
        'weight' => 0,
      ])->setDisplayConfigurable('form', TRUE);
  }

}
