<?php

declare(strict_types=1);

namespace Drupal\agency_roster;

use Drupal\agency_roster\Exception\RosterRefusal;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\user\UserInterface;

/**
 * Requires the explicit roster grant on a fresh, active account.
 */
final class RosterAuthority {

  /**
   * Drupal permission named by the ontology for every roster action.
   */
  public const PERMISSION = 'coordinate agency roster';

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
  ) {}

  /**
   * Returns the coordinator, or refuses with forbidden.
   *
   * User 1 and roles with every permission are refused without the
   * explicit grant. The account is reloaded so a revoked grant or a
   * blocked account takes effect at once.
   */
  public function coordinator(): UserInterface {
    $user = $this->entities->getStorage('user')
      ->loadUnchanged($this->currentUser->id());
    if (!$user instanceof UserInterface || !$user->isActive()
      || $user->isAnonymous()
      || !$this->permissions->hasExplicitPermission(
        $this->currentUser,
        self::PERMISSION,
      )
      || !$this->permissions->hasExplicitPermission(
        $user,
        self::PERMISSION,
      )) {
      throw new RosterRefusal('forbidden');
    }
    return $user;
  }

}
