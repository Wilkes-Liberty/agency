<?php

declare(strict_types=1);

namespace Drupal\agency\Assignment;

/**
 * Shared contract for assignment and engagement review authority reads.
 *
 * The engagement module provides the reads and other modules, such as
 * expense, consume them inside their own write transaction. Neither module
 * depends on the other's classes.
 *
 * Every method runs inside the caller's transaction on the shared
 * connection. It reads the latest committed rows with locking reads and
 * holds those locks until the caller's transaction ends, so a concurrent
 * revocation either is seen or is ordered after the caller. It never
 * writes, commits or grants. Outside a transaction it throws
 * \LogicException.
 */
interface AssignmentAuthorityInterface {

  /**
   * Reads the person an assignment names and whether it is current.
   *
   * @param string $assignmentUuid
   *   The assignment UUID.
   *
   * @return array{person: string, current: bool}|null
   *   NULL when no assignment has that UUID. Current means accepted on an
   *   active engagement.
   */
  public function assignment(string $assignmentUuid): ?array;

  /**
   * Whether a person currently reviews the assignment's engagement.
   *
   * The person must hold one accepted reviewer assignment on the same
   * engagement and tenant, and the engagement must be active.
   *
   * @param string $personUuid
   *   The reviewer's person UUID.
   * @param string $assignmentUuid
   *   The assignment whose engagement is reviewed.
   */
  public function reviewsEngagement(string $personUuid, string $assignmentUuid): bool;

}
