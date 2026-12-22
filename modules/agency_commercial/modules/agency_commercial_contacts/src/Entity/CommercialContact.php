<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts\Entity;

use Drupal\Component\Uuid\Uuid;
use Drupal\agency_commercial\ContactMigration\ContactFieldDefinitions;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Native private record with retained revision history and no public routes.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_commercial_contact",
 *   label = @Translation("Private commercial contact"),
 *   handlers = {
 *     "access" = "Drupal\agency_commercial\Access\DenyAccess",
 *     "storage" = "Drupal\agency_migrate\SharedIdentityStorage",
 *     "storage_schema" = "Drupal\agency_commercial_contacts\ContactStorageSchema"
 *   },
 *   base_table = "agency_commercial_contact",
 *   revision_table = "agency_commercial_contact_revision",
 *   entity_keys = {
 *     "id" = "id", "uuid" = "uuid",
 *     "revision" = "revision_id", "label" = "label"
 *   },
 *   revision_metadata_keys = {
 *     "revision_user" = "revision_user",
 *     "revision_created" = "revision_created",
 *     "revision_log_message" = "revision_log_message"
 *   },
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_commercial_contact',
  label: new TranslatableMarkup('Private commercial contact'),
  handlers: [
    'access' => 'Drupal\\agency_commercial\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_migrate\\SharedIdentityStorage',
    'storage_schema' => 'Drupal\\agency_commercial_contacts\\ContactStorageSchema',
  ],
  base_table: 'agency_commercial_contact',
  revision_table: 'agency_commercial_contact_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id', 'label' => 'label'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class CommercialContact extends RevisionableContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')->setLabel(t('Changed'))->setRevisionable(TRUE);
    $fields += ContactFieldDefinitions::recordFields('agency_commercial_contact');
    // A merge can target either reviewed root kind, so it is not an entity
    // reference restricted to person-shaped contacts. Retain the source ID.
    unset($fields['merged_into']);
    foreach (['tenant_uuid', 'person_uuid', 'owner_uuid', 'client_user_uuid', 'revision_user_uuid', 'merged_into_uuid'] as $name) {
      $fields[$name] = BaseFieldDefinition::create('string')->setLabel(ucfirst(str_replace('_', ' ', $name)))
        ->setSetting('max_length', 36)->setRevisionable(TRUE)->addPropertyConstraints('value', ['Uuid' => []]);
    }
    $fields['tenant_uuid']->setRequired(TRUE);
    $fields['owner_uuid']->setRequired(TRUE);
    $fields['merged_into_id'] = BaseFieldDefinition::create('integer')->setLabel(t('Original merged contact ID'))->setRevisionable(TRUE);
    $fields['merged_into_kind'] = BaseFieldDefinition::create('list_string')->setLabel(t('Merged contact kind'))->setRevisionable(TRUE)
      ->setSetting('allowed_values', ['person' => 'Person', 'organization' => 'Organization']);
    return $fields;
  }

  /**
   * Ordinary saves require an independently qualified domain writer.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    \Drupal::service('agency_commercial_contacts.write_guard')->assertWriting($this);
    if (!Uuid::isValid((string) $this->get('tenant_uuid')->value)) {
      throw new \LogicException('contact_values_invalid');
    }
  }

}
