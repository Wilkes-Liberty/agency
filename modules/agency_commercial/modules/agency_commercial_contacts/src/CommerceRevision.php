<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\ContactFields;
use Drupal\Component\Uuid\Uuid;

/**
 * Lossless typed SQL representation of one private commerce revision.
 *
 * Also supplies the optional module installation schema.
 */
final class CommerceRevision {

  private const REFERENCES = ['owner', 'client_user', 'revision_user', 'merged_into'];

  /**
   * Defines typed properties, excluding root identity and reference bindings.
   */
  private static function properties(bool $telephone2 = FALSE): array {
    return array_diff_key(ContactFields::propertyTypes($telephone2), array_flip([
      'id', 'uuid', 'revision_id', ...self::REFERENCES,
    ]));
  }

  /**
   * Installs values in typed columns, with explicit item-list presence.
   */
  public static function schema(): array {
    $integer = ['type' => 'int', 'size' => 'big', 'not null' => FALSE];
    $text = ['type' => 'text', 'size' => 'big', 'not null' => FALSE];
    $fields = [
      'organization_uuid' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE],
      'revision_id' => $integer + ['description' => 'The original Organization VID.'],
      'langcode' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
    ];
    $fields['revision_id']['not null'] = TRUE;
    // The old layout has no E.164 property. A NULL value alone cannot
    // distinguish that layout from a Telephone 2 item with no parsed number.
    $fields['phone_e164_present'] = ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE, 'default' => 0];
    foreach (self::properties(TRUE) as $name => $properties) {
      $fields[$name . '_present'] = ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE];
      foreach ($properties as $property => $type) {
        $fields[$name . '_' . $property] = in_array($type, ['integer', 'timestamp', 'boolean'], TRUE) ? $integer : $text;
      }
    }
    foreach (self::REFERENCES as $reference) {
      $fields[$reference . '_id'] = $integer;
      $fields[$reference . '_uuid'] = ['type' => 'varchar_ascii', 'length' => 36, 'not null' => FALSE];
    }
    $fields['merged_into_kind'] = ['type' => 'varchar_ascii', 'length' => 16, 'not null' => FALSE];
    return [
      'description' => 'Private typed commerce values sharing Organization revision identity.',
      'fields' => $fields,
      'primary key' => ['organization_uuid', 'revision_id'],
      'unique keys' => ['revision' => ['revision_id']],
    ];
  }

  /**
   * Encodes the reviewed projection without normalizing source values.
   */
  public static function encode(string $uuid, array $revision): array {
    if (!Uuid::isValid($uuid) || count($revision) !== 8
      || !is_int($revision['revision_id'] ?? NULL) || $revision['revision_id'] < 1
      || !is_bool($revision['default'] ?? NULL)
      || !is_string($revision['langcode'] ?? NULL) || $revision['langcode'] === '' || mb_strlen($revision['langcode']) > 255
      || !is_array($revision['fields'] ?? NULL) || array_keys($revision['fields']) !== array_keys(self::properties())) {
      throw new \InvalidArgumentException('commerce_history_invalid');
    }
    $row = [
      'organization_uuid' => $uuid,
      'revision_id' => $revision['revision_id'],
      'langcode' => $revision['langcode'],
    ];
    $phone = $revision['fields']['phone'][0] ?? NULL;
    $telephone2 = is_array($phone) && array_key_exists('e164', $phone);
    $row['phone_e164_present'] = (int) $telephone2;
    $row['phone_e164'] = NULL;
    foreach (self::properties($telephone2) as $name => $properties) {
      $items = $revision['fields'][$name];
      if (!is_array($items) || !array_is_list($items) || count($items) > 1
        || ($items && (!is_array($items[0]) || array_keys($items[0]) !== array_keys($properties)))) {
        throw new \InvalidArgumentException('commerce_history_invalid');
      }
      $row[$name . '_present'] = (int) ($items !== []);
      foreach ($properties as $property => $type) {
        $value = $items[0][$property] ?? NULL;
        $valid = $value === NULL || match ($type) {
          'integer', 'timestamp' => is_int($value),
          'boolean' => is_bool($value),
          default => is_string($value),
        };
        if (!$valid) {
          throw new \InvalidArgumentException('commerce_history_invalid');
        }
        $row[$name . '_' . $property] = is_bool($value) ? (int) $value : $value;
      }
    }
    foreach (self::REFERENCES as $reference) {
      if (!array_key_exists($reference, $revision)) {
        throw new \InvalidArgumentException('commerce_binding_invalid');
      }
      $binding = $revision[$reference];
      $merged = $reference === 'merged_into';
      if ($binding !== NULL && (!is_array($binding) || count($binding) !== ($merged ? 3 : 2)
        || !is_int($binding['id'] ?? NULL) || $binding['id'] < 0 || !array_key_exists('uuid', $binding)
        || ($binding['id'] === 0 ? ($reference !== 'revision_user' || $binding['uuid'] !== NULL) : (!is_string($binding['uuid']) || !Uuid::isValid($binding['uuid'])))
        || ($merged && !in_array($binding['kind'] ?? NULL, ['person', 'organization'], TRUE)))) {
        throw new \InvalidArgumentException('commerce_binding_invalid');
      }
      if ($reference === 'owner' && $binding === NULL) {
        throw new \InvalidArgumentException('commerce_binding_invalid');
      }
      $row[$reference . '_id'] = $binding['id'] ?? NULL;
      $row[$reference . '_uuid'] = $binding['uuid'] ?? NULL;
    }
    $row['merged_into_kind'] = $revision['merged_into']['kind'] ?? NULL;
    return $row;
  }

  /**
   * Recovers exact PHP scalar types and absent item lists from SQL values.
   */
  public static function decode(array $row, bool $default): array {
    $revision = [
      'revision_id' => (int) $row['revision_id'],
      'default' => $default,
      'langcode' => $row['langcode'],
      'fields' => [],
    ];
    $telephone2 = self::flag($row['phone_e164_present'] ?? NULL);
    if (!array_key_exists('phone_e164', $row)
      || ($telephone2 && !self::flag($row['phone_present'] ?? NULL))
      || (!$telephone2 && $row['phone_e164'] !== NULL)) {
      throw new \LogicException('commerce_history_invalid');
    }
    foreach (self::properties($telephone2) as $name => $properties) {
      $items = [];
      if (self::flag($row[$name . '_present'])) {
        $item = [];
        foreach ($properties as $property => $type) {
          $value = $row[$name . '_' . $property];
          $item[$property] = $value === NULL ? NULL : match ($type) {
            'integer', 'timestamp' => (int) $value,
            'boolean' => self::flag($value),
            default => $value,
          };
        }
        $items[] = $item;
      }
      if (!$items) {
        foreach (array_keys($properties) as $property) {
          if ($row[$name . '_' . $property] !== NULL) {
            throw new \LogicException('commerce_history_invalid');
          }
        }
      }
      $revision['fields'][$name] = $items;
    }
    foreach (self::REFERENCES as $reference) {
      $id = $row[$reference . '_id'];
      if ($id === NULL && ($row[$reference . '_uuid'] !== NULL
        || ($reference === 'merged_into' && $row['merged_into_kind'] !== NULL))) {
        throw new \LogicException('commerce_binding_invalid');
      }
      $revision[$reference] = $id === NULL ? NULL : ($reference === 'merged_into'
        ? ['kind' => $row['merged_into_kind'], 'uuid' => $row[$reference . '_uuid'], 'id' => (int) $id]
        : ['id' => (int) $id, 'uuid' => $row[$reference . '_uuid']]);
    }
    self::encode($row['organization_uuid'], $revision);
    return $revision;
  }

  /**
   * Refuses malformed stored flags instead of silently coercing history.
   */
  private static function flag(mixed $value): bool {
    if (!in_array($value, [0, 1, '0', '1'], TRUE)) {
      throw new \LogicException('commerce_history_invalid');
    }
    return (bool) $value;
  }

}
