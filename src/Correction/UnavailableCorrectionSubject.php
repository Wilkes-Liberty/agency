<?php

declare(strict_types=1);

namespace Drupal\agency\Correction;

/**
 * Package default: no principal is entitled until identity is installed.
 */
final class UnavailableCorrectionSubject implements CorrectionSubjectInterface {

  /**
   * {@inheritdoc}
   */
  public function currentPerson(): ?string {
    return NULL;
  }

}
