<?php

declare(strict_types=1);

namespace Drupal\agency_availability;

use Drupal\agency_availability\Exception\AvailabilityRefusal;
use Drupal\agency_staff\Identity\IdentityProviderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\user\UserInterface;

/**
 * Resolves a fresh, explicitly granted, host-eligible hold coordinator.
 */
final class CoordinatorAccess {

  /**
   * The local permission named by the ontology for hold actions.
   */
  public const PERMISSION = 'coordinate agency availability holds';

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
    private readonly IdentityProviderInterface $identity,
  ) {}

  /**
   * Returns the coordinator or refuses as forbidden.
   *
   * User 1 does not pass by the administrator shortcut. The host identity
   * port must attest a human coordinator; the package default refuses.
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
      || !$this->permissions->hasExplicitPermission($user, self::PERMISSION)
      || !$this->identity->coordinatorEligible($this->currentUser)
      || !$this->identity->coordinatorEligible($user)) {
      throw new AvailabilityRefusal('forbidden');
    }
    return $user;
  }

  /**
   * Returns the opaque actor hash for a coordinator.
   */
  public static function actorHash(UserInterface $user): string {
    return hash('sha256', 'coordinator:' . $user->id());
  }

}
