<?php

declare(strict_types=1);

namespace Drupal\agency_migrate_test\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\Plugin\Field\FieldType\StringItem;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Synthetic field whose post-save asks core to write the value again.
 *
 * @\Drupal\Core\Field\Annotation\FieldType(
 *   id = "agency_migrate_resave_probe",
 *   label = @Translation("Resave probe"),
 *   no_ui = true,
 *   default_widget = "string_textfield",
 *   default_formatter = "string"
 * )
 */
#[FieldType(
  id: 'agency_migrate_resave_probe',
  label: new TranslatableMarkup('Resave probe'),
  no_ui: TRUE,
  default_widget: 'string_textfield',
  default_formatter: 'string',
)]
final class ResaveProbeItem extends StringItem {

  /**
   * {@inheritdoc}
   */
  public function postSave($update) {
    return TRUE;
  }

}
