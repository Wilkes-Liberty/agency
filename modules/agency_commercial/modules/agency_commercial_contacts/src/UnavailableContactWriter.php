<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial_contacts\Entity\CommercialContact;

/**
 * Installation registers empty storage without qualifying an operation writer.
 */
final class UnavailableContactWriter implements ContactWriteGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialContact $record): void {
    throw new \LogicException('contact_writer_unqualified');
  }

}
