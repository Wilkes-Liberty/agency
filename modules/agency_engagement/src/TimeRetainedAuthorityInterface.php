<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Verifies imported capability custody inside the provider's owned transaction.
 */
interface TimeRetainedAuthorityInterface {

  /**
   * Refuses unless immutable custody proves this exact retained assignment.
   *
   * The host must use the same locked authority generation and database to
   * verify source/native history, assignment/work/capability and explicitly
   * reviewed historical Person/account ownership. A digest supplied by the
   * record is not proof. This callback is read-only and may not replace or
   * commit the transaction, mutate records, or perform external effects.
   * The descriptor pins the original retained revision. A legitimate accept or
   * revoke may append a new current revision before the final repeated check;
   * verify immutable original custody and stable current identity/capability,
   * not equality between the original revision and the current head.
   * Consent remains unknown: retained authority is not voluntary acceptance.
   *
   * @param \Drupal\agency_engagement\TimeActor $actor
   *   Currently authorized actor; a coordinator may inspect another assignee.
   * @param array $assignment
   *   Exact id, uuid, revision, tenant, person, engagement_uuid and capability.
   * @param array $provenance
   *   Closed source_type, source_uuid, source_revision and crosswalk_digest.
   */
  public function retainedAssignment(TimeActor $actor, array $assignment, array $provenance): void;

}
