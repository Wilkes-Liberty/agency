<?php

declare(strict_types=1);

namespace Drupal\agency\Correction;

/**
 * Implemented by the module that owns a correctable record type.
 *
 * Tag the service with agency.correction_target. Only the module that
 * provides the target entity type may own its corrections, and only that
 * module's amend action applies or declines them.
 */
interface CorrectionTargetInterface {

  /**
   * The entity type id this owner corrects, such as agency_arrangement.
   */
  public function targetEntityType(): string;

  /**
   * The owner's amend action id recorded on a resolved correction.
   */
  public function resolvingAction(): string;

  /**
   * Returns the subject person UUID of one exact stored revision.
   *
   * @param string $uuid
   *   Target record UUID.
   * @param int $revisionId
   *   Target revision id, which must belong to that record.
   *
   * @return string|null
   *   The subject person UUID, or NULL when no such revision exists.
   */
  public function subjectOf(string $uuid, int $revisionId): ?string;

}
