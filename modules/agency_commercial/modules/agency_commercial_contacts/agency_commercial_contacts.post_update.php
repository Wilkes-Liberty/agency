<?php

/**
 * @file
 * Post-update functions for Agency Commercial Contacts.
 */

declare(strict_types=1);

use Drupal\agency_commercial_contacts\TelephoneValidationRetirement;

/**
 * Removes the stale Telephone Validation entry when it is safe to do so.
 */
function agency_commercial_contacts_post_update_retire_telephone_validation(): string {
  $message = (new TelephoneValidationRetirement(
    \Drupal::configFactory(),
    \Drupal::service('extension.list.module'),
    \Drupal::service('update.update_hook_registry'),
    \Drupal::service('keyvalue'),
  ))->retire();
  // Returning success here would consume the only automatic retirement.
  if (array_key_exists(TelephoneValidationRetirement::MODULE, \Drupal::config('core.extension')->get('module') ?? [])) {
    throw new \RuntimeException($message);
  }
  \Drupal::logger('agency_commercial_contacts')->notice($message);
  return $message;
}
