<?php

declare(strict_types=1);

namespace Drupal\agency_organization\Entity;

use Drupal\Component\Uuid\Uuid;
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
 *   id = "agency_organization",
 *   label = @Translation("Organization"),
 *   handlers = {
 *     "access" = "Drupal\agency_workforce\Access\DenyAccess",
 *     "storage" = "Drupal\agency_migrate\SharedIdentityStorage"
 *   },
 *   base_table = "agency_organization",
 *   revision_table = "agency_organization_revision",
 *   entity_keys = {"id" = "id", "uuid" = "uuid", "revision" = "revision_id"},
 *   revision_metadata_keys = {
 *     "revision_user" = "revision_user",
 *     "revision_created" = "revision_created",
 *     "revision_log_message" = "revision_log_message"
 *   },
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_organization',
  label: new TranslatableMarkup('Organization'),
  handlers: [
    'access' => 'Drupal\\agency_workforce\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_migrate\\SharedIdentityStorage',
  ],
  base_table: 'agency_organization',
  revision_table: 'agency_organization_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_user' => 'revision_user',
    'revision_created' => 'revision_created',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class Organization extends RevisionableContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')->setLabel(t('Changed'))->setRevisionable(TRUE);
    foreach ([
      'tenant_uuid' => 36,
      'display_name' => 255,
      'legal_name' => 255,
      'kind' => 64,
      'status' => 32,
      'visibility' => 32,
    ] as $name => $length) {
      $fields[$name] = BaseFieldDefinition::create('string')->setLabel(ucfirst(str_replace('_', ' ', $name)))
        ->setSetting('max_length', $length)->setRevisionable(TRUE);
    }
    $fields['tenant_uuid']->setRequired(TRUE)->addPropertyConstraints('value', ['Uuid' => []]);
    $fields['status']->setRequired(TRUE)->setDefaultValue('active');
    $fields['visibility']->setRequired(TRUE)->setDefaultValue('private');
    return $fields;
  }

  /**
   * Ordinary saves require an independently qualified domain writer.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    \Drupal::service('agency_organization.write_guard')->assertWriting($this);
    if (!Uuid::isValid((string) $this->get('tenant_uuid')->value)
      || !in_array($this->get('status')->value, ['active', 'archived'], TRUE)
      || !in_array($this->get('visibility')->value, ['private', 'shareable'], TRUE)) {
      throw new \LogicException('organization_values_invalid');
    }
  }

}
