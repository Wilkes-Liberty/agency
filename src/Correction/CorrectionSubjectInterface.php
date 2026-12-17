<?php

declare(strict_types=1);

namespace Drupal\agency\Correction;

/**
 * Resolves the acting entitled principal to the person it is bound to.
 */
interface CorrectionSubjectInterface {

  /**
   * Returns the person UUID of the fresh, active, bound principal.
   *
   * @return string|null
   *   The person UUID, or NULL when no entitled principal is available.
   */
  public function currentPerson(): ?string;

}
