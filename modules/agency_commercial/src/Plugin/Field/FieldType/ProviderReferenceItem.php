<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * Stores independent provider identity without loading or owning its content.
 *
 * @FieldType(
 *   id = "agency_provider_reference",
 *   label = @Translation("Independent provider record identity"),
 *   no_ui = TRUE
 * )
 */
#[FieldType(
  id: 'agency_provider_reference',
  label: new TranslatableMarkup('Independent provider record identity'),
  no_ui: TRUE,
)]
final class ProviderReferenceItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'target_type' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Provider entity type'))->setRequired(TRUE)
        ->addConstraint('Regex', ['pattern' => '/^[a-z][a-z0-9_]{0,63}$/D'])->addConstraint('NotBlank'),
      'target_id' => DataDefinition::create('integer')->setLabel(new TranslatableMarkup('Provider record ID'))->setRequired(TRUE)
        ->addConstraint('Range', ['min' => 1]),
      'target_uuid' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Provider record UUID'))->setRequired(TRUE)
        ->addConstraint('Uuid')->addConstraint('NotBlank'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'target_type' => ['type' => 'varchar_ascii', 'length' => 64],
        'target_id' => ['type' => 'int', 'unsigned' => TRUE],
        'target_uuid' => ['type' => 'varchar_ascii', 'length' => 36],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): string {
    return 'target_id';
  }

  /**
   * Incomplete identities must reach validation instead of being discarded.
   */
  public function isEmpty(): bool {
    foreach (['target_type', 'target_id', 'target_uuid'] as $name) {
      $value = $this->get($name)->getValue();
      if ($value !== NULL && $value !== '') {
        return FALSE;
      }
    }
    return TRUE;
  }

}
