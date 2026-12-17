<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Shared proposal storage with explicit identity fields.
 */
abstract class ProposalRecord extends ContentEntityBase {

  /**
   * Scalar fields declared by each record, keyed by name.
   *
   * Types: string, string_long, uuid_string, integer, boolean, timestamp,
   * user (a user entity reference) and term:VOCABULARY (a taxonomy term
   * reference limited to one vocabulary) and list:A,B (a closed list of
   * allowed values, used for lifecycle states and decisions).
   *
   * @var array<string, string>
   */
  protected const FIELDS = [];

  /**
   * Whether the record carries a changed timestamp.
   */
  protected const CHANGED = TRUE;

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   *
   * @var array<string, string>
   */
  public const MARKINGS = [];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(
    EntityTypeInterface $entity_type,
  ): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));
    if (static::CHANGED) {
      $fields['changed'] = BaseFieldDefinition::create('changed')
        ->setLabel(t('Changed'));
    }
    foreach (static::FIELDS as $name => $type) {
      $fields[$name] = self::field($type)
        ->setLabel(ucfirst(str_replace('_', ' ', $name)));
    }
    if ($entity_type->isRevisionable()) {
      $fields['revision_created'] = BaseFieldDefinition::create('timestamp')
        ->setLabel(t('Revision time'))
        ->setRevisionable(TRUE);
      $skip = ['id', 'uuid', 'revision_id'];
      foreach (array_diff(array_keys($fields), $skip) as $name) {
        if ($fields[$name] instanceof BaseFieldDefinition) {
          $fields[$name]->setRevisionable(TRUE);
        }
      }
    }
    return $fields;
  }

  /**
   * Maps an ontology property type onto a Drupal base field.
   */
  private static function field(string $type): BaseFieldDefinition {
    if (str_starts_with($type, 'list:')) {
      $values = explode(',', substr($type, 5));
      return BaseFieldDefinition::create('list_string')
        ->setSetting('allowed_values', array_combine($values, $values));
    }
    if (str_starts_with($type, 'term:')) {
      $vocabulary = substr($type, 5);
      return BaseFieldDefinition::create('entity_reference')
        ->setSetting('target_type', 'taxonomy_term')
        ->setSetting('handler', 'default:taxonomy_term')
        ->setSetting('handler_settings', [
          'target_bundles' => [$vocabulary => $vocabulary],
        ]);
    }
    return match ($type) {
      'string' => BaseFieldDefinition::create('string')
        ->setSetting('max_length', 255),
      'uuid_string' => BaseFieldDefinition::create('string')
        ->setSetting('max_length', 36),
      'user' => BaseFieldDefinition::create('entity_reference')
        ->setSetting('target_type', 'user'),
      default => BaseFieldDefinition::create($type),
    };
  }

}
