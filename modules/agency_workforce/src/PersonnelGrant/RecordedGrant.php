<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

/**
 * An immutable workforce grant registration on the Agency ledger.
 *
 * @internal
 */
final readonly class RecordedGrant {

  public function __construct(
    public GrantCoordinates $grant,
    public int $generation,
    public string $origin,
  ) {}

  /**
   * Compares all material native grant coordinates.
   */
  public function matches(GrantCoordinates $grant): bool {
    return $this->grant->coordinates() === $grant->coordinates();
  }

}
