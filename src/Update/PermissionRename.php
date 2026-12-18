<?php

declare(strict_types=1);

namespace Drupal\agency\Update;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\RoleInterface;

/**
 * Moves a renamed permission to the roles that held the earlier name.
 *
 * Shared by post-update functions. A role gains only the new name of a
 * grant it held; no other grant is added.
 */
final class PermissionRename {

  /**
   * Replaces one permission name with another on every role.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   The entity type manager.
   * @param string $from
   *   The earlier permission name.
   * @param string $to
   *   The permission name that replaces it.
   *
   * @return list<string>
   *   Sorted ids of the roles that changed.
   */
  public static function move(EntityTypeManagerInterface $entities, string $from, string $to): array {
    $changed = [];
    foreach ($entities->getStorage('user_role')->loadMultiple() as $role) {
      if (!$role instanceof RoleInterface || !$role->hasPermission($from)) {
        continue;
      }
      $role->revokePermission($from);
      $role->grantPermission($to);
      $role->save();
      $changed[] = (string) $role->id();
    }
    sort($changed);
    return $changed;
  }

}
