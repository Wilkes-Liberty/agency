<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial_contacts\Entity\CommercialContact;

/**
 * Trusted current authorization and exact-operation guard for native roots.
 *
 * Implementations must bind this exact object to an authorized operation,
 * verify the current tenant and actor, preserve immutable identity and require
 * transactional evidence. Entity input cannot provide a write permit. Shared
 * identity allocation independently checks current authority and writer fences.
 */
interface ContactWriteGuardInterface {

  /**
   * Refuses any save not owned by the currently authorized domain operation.
   */
  public function assertWriting(CommercialContact $record): void;

}
