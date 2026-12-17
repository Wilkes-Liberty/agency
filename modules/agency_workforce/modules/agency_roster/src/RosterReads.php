<?php

declare(strict_types=1);

namespace Drupal\agency_roster;

use Drupal\agency_roster\Entity\RosterParticipation;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * The roster: a read over active participation, not a stored container.
 */
final class RosterReads {

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly RosterAuthority $authority,
    private readonly RelationshipEvidence $relationships,
  ) {}

  /**
   * Lists active participation for an explicit roster coordinator.
   *
   * Paused and departed participation is not on the roster. A later
   * suspension or revocation of the entitlement behind the join does not
   * remove the participation: the row stays and access_suspended reads
   * TRUE. The flag is computed on each read and never stored.
   *
   * @return list<array{participation_id: string, person_id: string, revision_id: int, effective_from: int, access_suspended: bool}>
   *   Active rows ordered by participation id.
   */
  public function activeRoster(): array {
    $this->authority->coordinator();
    $storage = $this->entities->getStorage('agency_roster_participation');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 'active')
      ->sort('id')
      ->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $participation) {
      if (!$participation instanceof RosterParticipation) {
        continue;
      }
      $person = (string) $participation->get('person_uuid')->value;
      $rows[] = [
        'participation_id' => (string) $participation->uuid(),
        'person_id' => $person,
        'revision_id' => (int) $participation->getRevisionId(),
        'effective_from' => (int) $participation->get('effective_from')->value,
        'access_suspended' => !$this->relationships->approved($person),
      ];
    }
    return $rows;
  }

}
