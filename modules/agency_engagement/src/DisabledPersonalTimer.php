<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reading personal time never implicitly enables timer commands.
 */
final class DisabledPersonalTimer implements PersonalTimerInterface {

  /**
   * {@inheritdoc}
   */
  public function allows(AccountInterface $account): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function scope(AccountInterface $account): string {
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function startTimer(string $scope, string $key, int $engagement, string $timezone, string $trackerItemRef = ''): array {
    throw new AccessDeniedHttpException();
  }

  /**
   * {@inheritdoc}
   */
  public function stopTimer(string $scope, string $key, int $session, int $expectedRevision): array {
    throw new AccessDeniedHttpException();
  }

}
