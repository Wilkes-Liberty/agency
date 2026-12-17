<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency_credential\CredentialPrincipalInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Test binding from synthetic accounts to synthetic person UUIDs.
 */
final class SyntheticPrincipal implements CredentialPrincipalInterface {

  /**
   * State key holding the uid to person map.
   */
  public const KEY = 'agency_credential_test.bindings';

  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function personFor(AccountInterface $account): ?string {
    $map = $this->state->get(self::KEY, []);
    return $map[(int) $account->id()] ?? NULL;
  }

}
