<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Entity\EntityInterface;

/**
 * Records the stored phone a validated record started from.
 *
 * Some native writes validate an unsaved view of a record whose history lives
 * elsewhere, such as an organization's commercial component. The writer
 * records the prior stored phone for that exact object so an unchanged value
 * is not treated as new input. Only code can record a baseline; it is held
 * per object and disappears with it.
 */
final class PhoneInputBaseline {

  /**
   * Prior stored phones keyed by entity object.
   *
   * @var \WeakMap<\Drupal\Core\Entity\EntityInterface, string|null>|null
   */
  private static ?\WeakMap $baselines = NULL;

  /**
   * Records the stored phone of the revision this object was built from.
   */
  public static function remember(EntityInterface $entity, ?string $phone): void {
    self::$baselines ??= new \WeakMap();
    self::$baselines[$entity] = $phone;
  }

  /**
   * Reports whether a baseline was recorded, and returns it.
   *
   * @return array{0: bool, 1: string|null}
   *   Whether a baseline exists, and the stored phone.
   */
  public static function lookup(EntityInterface $entity): array {
    if (self::$baselines === NULL || !self::$baselines->offsetExists($entity)) {
      return [FALSE, NULL];
    }
    return [TRUE, self::$baselines[$entity]];
  }

}
