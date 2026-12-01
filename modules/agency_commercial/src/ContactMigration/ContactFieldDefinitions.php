<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Typed contact values for a host's revisioned commercial source entity.
 *
 * This factory registers no entity type or authority.
 */
final class ContactFieldDefinitions {

  /**
   * Builds the existing email, telephone and address field contract.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   Fields keyed by their source names.
   */
  public static function build(): array {
    return [
      'email' => self::field('email', new TranslatableMarkup('Business email')),
      'phone' => self::field('telephone', new TranslatableMarkup('Business phone'))->addConstraint('Telephone'),
      'address' => self::field('address', new TranslatableMarkup('Business address')),
    ];
  }

  /**
   * Keeps form settings and revision semantics identical across consumers.
   */
  private static function field(string $type, TranslatableMarkup $label): BaseFieldDefinition {
    return BaseFieldDefinition::create($type)
      ->setLabel($label)
      ->setRevisionable(TRUE)
      ->setDisplayOptions('form', ['type' => $type . '_default', 'weight' => 0])
      ->setDisplayConfigurable('form', TRUE);
  }

}
