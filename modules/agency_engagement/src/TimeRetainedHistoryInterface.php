<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Purpose-specific custody for original imported revisions, never write access.
 */
interface TimeRetainedHistoryInterface {

  /**
   * Verifies the exact source submission member and both revision crosswalks.
   *
   * Descriptors contain id, uuid, revision, tenant, person, assignment_uuid.
   * Required proof binds the selected authority generation, immutable complete
   * histories and original source member relation to these exact revisions.
   * It runs read-only on the provider's owned connection and may not commit,
   * replace the transaction, mutate data, or perform external effects.
   */
  public function retainedSubmissionPin(TimeActor $actor, array $submission, array $entry): void;

  /**
   * Verifies the exact original amendment source and retained review relation.
   *
   * The same descriptor and transaction restrictions apply as to submission
   * pins. This proof does not authorize a current mutation of an original
   * retained_source entry revision or invent historical approval events.
   */
  public function retainedAmendmentSource(TimeActor $actor, array $amendment, array $entry): void;

}
