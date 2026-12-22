<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Recreates a phone base field as installed before Telephone 2.x.
 *
 * An installed definition keeps the schema it was installed with, so the
 * outdated schema, columns and field schema data are restored together.
 */
trait LegacyTelephoneStorageTrait {

  /**
   * Gives the installed phone field its schema from before Telephone 2.x.
   *
   * @param string $entityTypeId
   *   The entity type whose phone base field is reverted.
   *
   * @return array
   *   The e164 index names per shared table, which the upgrade must restore.
   */
  protected function revertToLegacyPhoneStorage(string $entityTypeId): array {
    $repository = $this->container->get('entity.last_installed_schema.repository');
    $legacy = clone $repository->getLastInstalledFieldStorageDefinitions($entityTypeId)['phone'];
    $schema = $legacy->getSchema();
    unset($schema['columns']['e164'], $schema['indexes']['e164']);
    (new \ReflectionProperty(BaseFieldDefinition::class, 'schema'))->setValue($legacy, $schema);
    $repository->setLastInstalledFieldStorageDefinition($legacy);

    $store = $this->container->get('keyvalue')->get('entity.storage_schema.sql');
    $key = $entityTypeId . '.field_schema_data.phone';
    $data = $store->get($key);
    $database = $this->container->get('database');
    $indexes = [];
    foreach ($data as $table => &$tableSchema) {
      foreach ($tableSchema['indexes'] ?? [] as $name => $fields) {
        if (in_array('phone__e164', $fields, TRUE)) {
          $database->schema()->dropIndex($table, $name);
          unset($tableSchema['indexes'][$name]);
          $indexes[$table][] = $name;
        }
      }
      $database->schema()->dropField($table, 'phone__e164');
      unset($tableSchema['fields']['phone__e164']);
    }
    unset($tableSchema);
    $store->set($key, $data);
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    return $indexes;
  }

}
