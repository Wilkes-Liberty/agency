<?php

declare(strict_types=1);

namespace Drupal\agency\Identity;

/**
 * Resolves the acting entitled principal to the person it is bound to.
 *
 * One shared port for every Agency module that acts for a person's own
 * records: corrections, credentials, availability offers and expenses.
 * The binding comes from the host's verified identity, never from request
 * parameters, roles or Discovery grants. The package default refuses;
 * agency_staff binds it to exact Discovery principal bindings.
 */
interface PersonBindingInterface {

  /**
   * Returns the person UUID of the fresh, active, bound principal.
   *
   * Implementations resolve the binding on each call.
   *
   * @return string|null
   *   The person UUID, or NULL when no entitled principal is available.
   *
   * @phpstan-impure
   */
  public function currentPerson(): ?string;

}
