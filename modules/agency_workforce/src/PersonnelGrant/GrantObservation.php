<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

/**
 * An immutable observation of a grant's registration and decision.
 *
 * @internal
 */
final readonly class GrantObservation {

  public function __construct(
    public RecordedGrant $record,
    public int $uses,
    public ?int $killThrough,
    public string $decision,
  ) {}

}
