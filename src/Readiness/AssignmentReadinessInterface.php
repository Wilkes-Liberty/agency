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

  /**
   * Same answer as readinessFor(), with the records it reads locked.
   *
   * Called inside the caller's transaction, such as assignment acceptance.
   * The implementation reads the latest committed records with locking
   * reads and holds those locks until the caller's transaction ends, so a
   * decision that commits concurrently is either seen or ordered after
   * the caller. Throws \LogicException outside a transaction.
   *
   * @param string $personUuid
   *   The person record UUID.
   * @param \Drupal\Core\Entity\FieldableEntityInterface $assignment
   *   The assignment record.
   *
   * @return array{ready: bool, reasons: list<array{requirement: string, kind: int, state: string}>}
   *   As readinessFor().
   */
  public function lockedReadinessFor(string $personUuid, FieldableEntityInterface $assignment): array;

}
