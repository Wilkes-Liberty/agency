<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Applies only the reviewed typed retirement edge to a guarded contact.
 *
 * @internal
 */
final class ContactRetirement {

  /**
   * Rejects incomplete, reflexive or already retired selections.
   */
  public static function apply(ContentEntityInterface $record, array $survivor, string $token): void {
    if (count($survivor) !== 3 || !in_array($survivor['kind'] ?? NULL, ['person', 'organization'], TRUE)
      || !is_int($survivor['id'] ?? NULL) || $survivor['id'] < 1 || $survivor['id'] === (int) $record->id()
      || !is_string($survivor['uuid'] ?? NULL) || !Uuid::isValid($survivor['uuid'])
      || $survivor['uuid'] === $record->uuid() || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
      throw new \InvalidArgumentException('contact_merge_pair_invalid');
    }
    foreach (['merged_into_kind', 'merged_into_id', 'merged_into_uuid', 'merge_token'] as $name) {
      if (!$record->get($name)->isEmpty()) {
        throw new \LogicException('contact_merge_pair_retired');
      }
    }
    $record->set('merged_into_kind', $survivor['kind'])
      ->set('merged_into_id', $survivor['id'])
      ->set('merged_into_uuid', $survivor['uuid'])
      ->set('merge_token', $token);
  }

  /**
   * Evaluates ordinary edit policy on the contact before retirement.
   */
  public static function activeShape(ContentEntityInterface $record): ContentEntityInterface {
    $active = clone $record;
    foreach (['merged_into_kind', 'merged_into_id', 'merged_into_uuid', 'merge_token'] as $name) {
      $active->set($name, NULL);
    }
    return $active;
  }

}
