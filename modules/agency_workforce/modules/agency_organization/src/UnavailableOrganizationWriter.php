<?php

declare(strict_types=1);

namespace Drupal\agency_organization;

use Drupal\agency_organization\Entity\Organization;

/**
 * Installation registers empty storage without qualifying an operation writer.
 */
final class UnavailableOrganizationWriter implements OrganizationWriteGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertWriting(Organization $record): void {
    throw new \LogicException('organization_writer_unqualified');
  }

}
