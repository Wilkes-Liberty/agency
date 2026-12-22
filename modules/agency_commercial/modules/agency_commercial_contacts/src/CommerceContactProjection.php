<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\ContactFields;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_organization\Entity\Organization;

/**
 * Private field projection for commercial rules, never a second saved root.
 *
 * @internal
 */
final class CommerceContactProjection {

  /**
   * Rehydrates a qualified component without loading another contact entity.
   */
  public static function record(Organization $root, ?array $revision = NULL): CommercialContact {
    $values = $revision['fields'] ?? [];
    $values += [
      'uuid' => $root->uuid(),
      'tenant_uuid' => $root->get('tenant_uuid')->value,
    ];
    if ($revision !== NULL) {
      $values['id'] = $root->id();
      $values['revision_id'] = $revision['revision_id'];
      foreach (['owner', 'client_user', 'revision_user'] as $name) {
        $values[$name] = $revision[$name] === NULL ? [] : [['target_id' => $revision[$name]['id']]];
        $values[$name . '_uuid'] = $revision[$name]['uuid'] ?? NULL;
      }
      foreach (['id', 'uuid', 'kind'] as $name) {
        $values['merged_into_' . $name] = $revision['merged_into'][$name] ?? NULL;
      }
    }
    $record = new CommercialContact([], 'agency_commercial_contact');
    if ($revision === NULL) {
      foreach ($record->getFields(FALSE) as $items) {
        $items->applyDefaultValue();
      }
    }
    foreach ($values as $field => $value) {
      $record->set($field, $value);
    }
    if ($revision !== NULL) {
      $record->enforceIsNew(FALSE);
      $record->updateLoadedRevisionId();
    }
    return $record;
  }

  /**
   * Projects a new private revision using the installed phone storage layout.
   */
  public static function revision(Organization $root, CommercialContact $record, ?string $langcode = NULL): array {
    $revision = [
      'revision_id' => (int) $root->getRevisionId(),
      'default' => $root->isDefaultRevision(),
      'langcode' => $langcode ?? $root->language()->getId(),
      'fields' => [],
    ];
    $phone = $record->get('phone')->getValue();
    // Reversal uses the installed layout, even for scalar inputs. Project
    // the nullable property without materializing it on the guarded record.
    $columns = $record->get('phone')->getFieldDefinition()->getFieldStorageDefinition()->getColumns();
    $telephone2 = isset($columns['e164']);
    if (!$telephone2 && array_key_exists('e164', $phone[0] ?? [])) {
      throw new \LogicException('commerce_history_invalid');
    }
    if (!isset($phone[0]['value']) && !isset($phone[0]['e164'])) {
      $phone = [];
    }
    foreach (ContactFields::propertyTypes($telephone2) as $name => $properties) {
      if (in_array($name, ['id', 'uuid', 'revision_id', 'owner', 'client_user', 'revision_user', 'merged_into'], TRUE)) {
        continue;
      }
      $items = $record->get($name);
      $revision['fields'][$name] = [];
      if ($items->count() > 1) {
        throw new \LogicException('commerce_history_invalid');
      }
      if ($name === 'phone' ? $phone !== [] : !$items->isEmpty()) {
        $item = [];
        foreach ($properties as $property => $type) {
          $value = $name === 'phone' ? ($phone[0][$property] ?? NULL) : $items->first()->get($property)->getValue();
          $item[$property] = $value === NULL ? NULL : match ($type) {
            'integer', 'timestamp' => (int) $value,
            'boolean' => (bool) $value,
            default => (string) $value,
          };
        }
        $revision['fields'][$name] = [$item];
      }
    }
    foreach (['owner', 'client_user', 'revision_user'] as $name) {
      $revision[$name] = $record->get($name)->isEmpty() ? NULL : [
        'id' => (int) $record->get($name)->target_id,
        'uuid' => $record->get($name . '_uuid')->value,
      ];
    }
    $revision['merged_into'] = $record->get('merged_into_id')->isEmpty() ? NULL : [
      'kind' => $record->get('merged_into_kind')->value,
      'uuid' => $record->get('merged_into_uuid')->value,
      'id' => (int) $record->get('merged_into_id')->value,
    ];
    CommerceRevision::encode($root->uuid(), $revision);
    return $revision;
  }

}
