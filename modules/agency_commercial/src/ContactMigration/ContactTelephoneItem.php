<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\telephone\Plugin\Field\FieldType\TelephoneItem;

/**
 * Telephone item for Agency contact phones.
 *
 * Telephone stores whatever its parser returns as the E.164 number, read in
 * the region cached in the field definition. A short value such as "123"
 * becomes "+1123", and an unreadable stored phone gains a false number on an
 * unrelated save. Agency contacts store E.164 only when PhoneNormalizer can
 * read the number, using the region configured at save time.
 *
 * The storage schema is Telephone's, so the field type and columns are
 * unchanged.
 */
class ContactTelephoneItem extends TelephoneItem {

  /**
   * {@inheritdoc}
   */
  public function preSave(): void {
    parent::preSave();
    $value = $this->get('value')->getValue();
    $this->set('e164', is_string($value) ? PhoneNormalizer::instance()->normalize($value) : NULL);
  }

}
