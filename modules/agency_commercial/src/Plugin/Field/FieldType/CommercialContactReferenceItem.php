<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * Identifies either commercial root without loading it or granting access.
 *
 * @FieldType(
 *   id = "agency_commercial_contact_reference",
 *   label = @Translation("Commercial contact identity"),
 *   no_ui = TRUE
 * )
 */
#[FieldType(
  id: 'agency_commercial_contact_reference',
  label: new TranslatableMarkup('Commercial contact identity'),
  no_ui: TRUE,
)]
final class CommercialContactReferenceItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'kind' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Contact kind'))->setRequired(TRUE)
        ->addConstraint('AllowedValues', ['choices' => ['person', 'organization']]),
      'target_id' => DataDefinition::create('integer')->setLabel(new TranslatableMarkup('Native ID'))->setRequired(TRUE)
        ->addConstraint('Range', ['min' => 1]),
      'target_uuid' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Native UUID'))->setRequired(TRUE)
        ->addConstraint('Uuid')->addConstraint('NotBlank'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'kind' => ['type' => 'varchar', 'length' => 12],
        'target_id' => ['type' => 'int', 'unsigned' => TRUE],
        'target_uuid' => ['type' => 'varchar_ascii', 'length' => 36],
      ],
      'indexes' => ['contact_identity' => ['kind', 'target_id', 'target_uuid']],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): string {
    return 'target_id';
  }

  /**
   * Partial tuples must reach validation instead of disappearing as empty.
   */
  public function isEmpty(): bool {
    foreach (['kind', 'target_id', 'target_uuid'] as $name) {
      $value = $this->get($name)->getValue();
      if ($value !== NULL && $value !== '') {
        return FALSE;
      }
    }
    return TRUE;
  }

}
