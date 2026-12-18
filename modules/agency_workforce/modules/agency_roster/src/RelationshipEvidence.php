<?php

declare(strict_types=1);

namespace Drupal\agency_roster;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads the Discovery evidence behind roster participation.
 *
 * Joining requires it. A later suspension or revocation does not remove
 * the participation; the roster read flags it instead. Reading changes
 * nothing and the answer is never stored.
 */
final class RelationshipEvidence {

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /**
   * Whether Discovery records show an approved relationship for a person.
   *
   * Approved means the participant accepted a moveForward proposal
   * (state moved_forward) and the relationship's entitlement is active,
   * not suspended or revoked.
   */
  public function approved(string $person): bool {
    $relationships = $this->entities->getStorage('agency_discovery')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('person_uuid', $person)
      ->condition('state', 'moved_forward')
      ->execute();
    if (!$relationships) {
      return FALSE;
    }
    $uuids = [];
    foreach ($this->entities->getStorage('agency_discovery')
      ->loadMultiple($relationships) as $relationship) {
      $uuids[] = (string) $relationship->uuid();
    }
    $active = (int) $this->entities->getStorage('agency_entitlement')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('relationship_uuid', $uuids, 'IN')
      ->condition('status', 'active')
      ->count()
      ->execute();
    return $active > 0;
  }

}
