<?php

declare(strict_types=1);

namespace Drupal\agency_credential;

use Drupal\Core\Session\AccountInterface;

/**
 * Refuses every principal until a host installs a trusted binding.
 */
final class UnavailableCredentialPrincipal implements CredentialPrincipalInterface {

  /**
   * {@inheritdoc}
   *
   * @phpstan-pure
   */
  public function personFor(AccountInterface $account): ?string {
    return NULL;
  }

}
