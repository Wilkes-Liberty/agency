<?php

declare(strict_types=1);

namespace Drupal\agency\Identity;

/**
 * Package default: no principal is entitled until identity is installed.
 */
final class UnavailablePersonBinding implements PersonBindingInterface {

  /**
   * {@inheritdoc}
   *
   * @phpstan-pure
   */
  public function currentPerson(): ?string {
    return NULL;
  }

}
