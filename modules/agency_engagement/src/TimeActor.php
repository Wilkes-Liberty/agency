<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Component\Uuid\Uuid;

/**
 * Fresh identity supplied by the installation's trusted authority adapter.
 */
final class TimeActor {

  public function __construct(
    public readonly int $uid,
    public readonly string $tenant,
    public readonly string $person,
  ) {
    if ($uid <= 1 || !Uuid::isValid($tenant) || !Uuid::isValid($person)) {
      throw new \InvalidArgumentException('Private time identity is unavailable.');
    }
  }

}
