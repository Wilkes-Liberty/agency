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
  ) {}

  /**
   * Lists active participation for an explicit roster coordinator.
   *
   * Paused and departed participation is not on the roster.
   *
   * @return list<array{participation_id: string, person_id: string, revision_id: int, effective_from: int}>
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
      $rows[] = [
        'participation_id' => (string) $participation->uuid(),
        'person_id' => (string) $participation->get('person_uuid')->value,
        'revision_id' => (int) $participation->getRevisionId(),
        'effective_from' => (int) $participation->get('effective_from')->value,
      ];
    }
    return $rows;
  }

}
