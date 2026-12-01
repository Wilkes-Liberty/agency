<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Native storage is inert until current authority and evidence are configured.
 */
final class UnavailableTimeEnvironment implements TimeEnvironmentInterface {

  /**
   * {@inheritdoc}
   */
  public function actor(string $permission): TimeActor {
    throw new AccessDeniedHttpException('Private time authority is unavailable.');
  }

  /**
   * {@inheritdoc}
   */
  public function person(string $tenant, string $person, string $capability): void {
    throw new AccessDeniedHttpException('Private time authority is unavailable.');
  }

  /**
   * {@inheritdoc}
   */
  public function organization(string $tenant, string $organization): void {
    throw new AccessDeniedHttpException('Private time authority is unavailable.');
  }

  /**
   * {@inheritdoc}
   */
  public function evidence(string $operation, array $metadata): void {
    throw new \LogicException('Private time evidence is unavailable.');
  }

}
