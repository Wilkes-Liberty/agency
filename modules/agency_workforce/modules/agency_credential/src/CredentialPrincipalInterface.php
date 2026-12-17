<?php

declare(strict_types=1);

namespace Drupal\agency_credential;

use Drupal\Core\Session\AccountInterface;

/**
 * Resolves the person record an account is entitled to act for.
 *
 * The host supplies this from its verified identity binding. Request
 * parameters, roles and Discovery grants cannot supply it. The package
 * default refuses every account.
 */
interface CredentialPrincipalInterface {

  /**
   * Returns the person UUID the account may act for, or NULL.
   *
   * Implementations resolve the binding freshly on each call and return
   * NULL when the account is unbound, suspended or cannot be verified.
   *
   * @phpstan-impure
   */
  public function personFor(AccountInterface $account): ?string;

}
