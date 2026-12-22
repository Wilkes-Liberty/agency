<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Indexes the columns the contact phone review filters on.
 *
 * The review report, its exports, the status count and the tenant lookup
 * select a tenant's current contacts whose E.164 number is empty.
 */
final class ContactStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index on the tenant and the normalized phone.
   */
  public const PHONE_INDEX = 'agency_commercial_contact__tenant_phone';

  /**
   * {@inheritdoc}
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE) {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $table = $entity_type->getBaseTable();
    // Before the Telephone 2 conversion the phone has no E.164 column.
    $phone = $this->fieldStorageDefinitions['phone'] ?? NULL;
    if ($table !== NULL && isset($this->fieldStorageDefinitions['tenant_uuid']) && $phone !== NULL && $phone->getType() === 'telephone') {
      $schema[$table]['indexes'][self::PHONE_INDEX] = ['tenant_uuid', 'phone__e164'];
    }
    return $schema;
  }

}
