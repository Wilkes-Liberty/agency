<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Required current identity and atomic evidence supplied by the installation.
 *
 * Implementations must not create identities or infer permissions from links.
 */
interface TimeEnvironmentInterface {

  /**
   * Resolves the current active account/person and checks explicit permission.
   *
   * Called inside the command's owned root transaction before its writer mutex.
   * Implementations acquire and retain current authority/generation locks on
   * that same connection before resolving identity. Repeated calls must verify
   * the current binding; they must not release those locks or commit the scope.
   */
  public function actor(string $permission): TimeActor;

  /**
   * Verifies an existing same-tenant Person eligible for the given capability.
   */
  public function person(string $tenant, string $person, string $capability): void;

  /**
   * Verifies an existing same-tenant Organization without exposing its fields.
   */
  public function organization(string $tenant, string $organization): void;

  /**
   * Persists minimized required evidence on the shared command connection.
   *
   * Throw when durable evidence cannot be committed with the record.
   */
  public function evidence(string $operation, array $metadata): void;

}
