<?php

declare(strict_types=1);

namespace Drupal\agency\Readiness;

use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Shared contract for the computed assignment readiness query.
 *
 * The workforce module provides the query and the engagement module consumes
 * it at acceptance. Neither module depends on the other's classes.
 */
interface AssignmentReadinessInterface {

  /**
   * Reports whether the person meets every requirement of the assignment.
   *
   * The result is computed on every call and never stored.
   *
   * @param string $personUuid
   *   The person record UUID.
   * @param \Drupal\Core\Entity\FieldableEntityInterface $assignment
   *   The assignment record.
   *
   * @return array{ready: bool, reasons: list<array{requirement: string, kind: int, state: string}>}
   *   Ready only when no requirement is unmet. Each reason names the
   *   requirement type, the credential kind term id and the state read for
   *   it.
   */
  public function readinessFor(string $personUuid, FieldableEntityInterface $assignment): array;

}
