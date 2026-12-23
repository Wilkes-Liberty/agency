<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Core\Session\AccountInterface;

/**
 * Host commands for the current contributor, including custody and retries.
 *
 * Both commands must recheck the actor, authority and target under lock.
 * Repeating a key with identical inputs must return the original result.
 */
interface PersonalTimerInterface {

  /**
   * Checks contributor access and whether timer writes can be reversed.
   */
  public function allows(AccountInterface $account): bool;

  /**
   * Binds host, tenant, contributor and generation. Empty denies access.
   */
  public function scope(AccountInterface $account): string;

  /**
   * Resolves the contributor assignment and starts a timer for that work.
   */
  public function startTimer(string $scope, string $key, int $engagement, string $timezone, string $trackerItemRef = ''): array;

  /**
   * Stops only the contributor's own session at the displayed revision.
   */
  public function stopTimer(string $scope, string $key, int $session, int $expectedRevision): array;

}
