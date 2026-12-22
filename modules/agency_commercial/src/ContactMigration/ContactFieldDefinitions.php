<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\agency_commercial\Vocabulary;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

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
    // People may type any common format. It is read in the phone region at
    // save time, kept as entered and normalized to E.164 only when it can be
    // read. Only new or changed input that cannot be read is refused; values
    // kept as received from a source system never block an edit. The region
    // is not a field setting, because field definitions are cached.
    $phone = self::field('telephone', new TranslatableMarkup('Business phone'))
      ->setSetting('validate_phone_number', FALSE)
      ->addConstraint('AgencyContactPhoneInput');
    $item = $phone->getItemDefinition();
    if (!$item instanceof DataDefinition) {
      throw new \LogicException('Contact phone items need a typed data definition.');
    }
    $item->setClass(ContactTelephoneItem::class);
    return [
      'email' => self::field('email', new TranslatableMarkup('Business email')),
      'phone' => $phone,
      'address' => self::field('address', new TranslatableMarkup('Business address')),
    ];
  }

  /**
   * Builds complete source-compatible commercial contact values.
   *
   * Identity and revision metadata belong to the enclosing entity. The host
   * supplies its merge target and optional client selection handler; references
   * and vocabulary values never establish a verified Person or Organization.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   Revisionable fields with the original storage and form settings.
   */
  public static function recordFields(string $mergeTarget): array {
    $fields = [
      'label' => self::field('string', new TranslatableMarkup('Name or business label'))->setRequired(TRUE),
      'organization_name' => self::field('string', new TranslatableMarkup('Organization')),
    ] + self::build();
    $fields['email_original'] = self::field('string', new TranslatableMarkup('Original email'))->setSetting('max_length', 1024);
    $fields['email_merge_hint'] = self::field('string', new TranslatableMarkup('Email merge hint'))->setSetting('case_sensitive', TRUE);
    $fields['email_match_key'] = self::field('string', new TranslatableMarkup('Email match key'));
    $fields['mailbox_kind'] = self::field('list_string', new TranslatableMarkup('Mailbox kind'))->setSetting('allowed_values', Vocabulary::options([
      'person' => 'Person',
      'role' => 'Role mailbox',
    ]));
    $fields['merge_token'] = self::field('string', new TranslatableMarkup('Merge review token'))->setSetting('max_length', 64);
    $fields['merged_into'] = self::field('entity_reference', new TranslatableMarkup('Merged into'))->setSetting('target_type', $mergeTarget);
    $fields['owner'] = self::field('entity_reference', new TranslatableMarkup('Owner'))->setSetting('target_type', 'user')->setRequired(TRUE);
    $fields['source'] = self::field('list_string', new TranslatableMarkup('Source'))->setRequired(TRUE)->setSetting('allowed_values', Vocabulary::options(Vocabulary::SOURCES));
    $fields['contact_restriction'] = self::field('list_string', new TranslatableMarkup('Contact restriction'))->setRequired(TRUE)->setDefaultValue('unspecified')->setSetting('allowed_values', Vocabulary::options(Vocabulary::RESTRICTIONS));
    $fields['client_user'] = self::field('entity_reference', new TranslatableMarkup('Client'))->setSetting('target_type', 'user');
    $fields['first_touch'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('First touch'))->setRevisionable(TRUE)->setReadOnly(TRUE);
    $fields['last_touch'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Last touch'))->setRevisionable(TRUE)->setReadOnly(TRUE);
    return $fields;
  }

  /**
   * Keeps form settings and revision semantics identical across consumers.
   */
  private static function field(string $type, TranslatableMarkup $label): BaseFieldDefinition {
    return BaseFieldDefinition::create($type)
      ->setLabel($label)
      ->setRevisionable(TRUE)
      ->setDisplayOptions('form', [
        'type' => match ($type) {
          'entity_reference' => 'entity_reference_autocomplete',
          'list_string' => 'options_select',
          'string' => 'string_textfield',
          default => $type . '_default',
        },
        'weight' => 0,
      ])
      ->setDisplayConfigurable('form', TRUE);
  }

}
