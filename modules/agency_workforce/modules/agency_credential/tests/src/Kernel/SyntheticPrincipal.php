<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency\Identity\PersonBindingInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;

/**
 * Test binding from the current synthetic account to a person UUID.
 */
final class SyntheticPrincipal implements PersonBindingInterface {

  /**
   * State key holding the uid to person map.
   */
  public const KEY = 'agency_credential_test.bindings';

  public function __construct(
    private readonly StateInterface $state,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function currentPerson(): ?string {
    $map = $this->state->get(self::KEY, []);
    return $map[(int) $this->currentUser->id()] ?? NULL;
  }

}
