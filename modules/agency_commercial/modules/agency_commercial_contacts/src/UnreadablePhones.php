<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Finds current contacts whose stored phone has no normalized number.
 *
 * A stored value with no E.164 number could not be read as a phone number,
 * because native writes and the update derive one whenever it parses.
 */
final class UnreadablePhones {

  /**
   * Resolves access before reading any contact, including for user one.
   */
  public static function tenant(): ?string {
    $account = \Drupal::currentUser();
    $id = 'agency_commercial_contacts.phone_review_grant';
    if (!$account->isAuthenticated() || !$account->hasPermission('review agency contact phones') || !\Drupal::hasService($id)) {
      return NULL;
    }
    $grant = \Drupal::service($id);
    $tenant = $grant instanceof PhoneReviewGrantInterface ? $grant->tenant($account) : NULL;
    return $tenant !== NULL && Uuid::isValid($tenant) ? $tenant : NULL;
  }

  /**
   * Selects current contact rows that need review.
   */
  public static function query(Connection $database, string $tenant): SelectInterface {
    return $database->select('agency_commercial_contact', 'c')
      ->fields('c', ['id', 'uuid', 'tenant_uuid', 'label', 'phone__value'])
      ->condition('c.tenant_uuid', $tenant)
      ->isNotNull('c.phone__value')
      ->condition('c.phone__value', '', '<>')
      ->isNull('c.phone__e164')
      ->orderBy('c.id');
  }

}
