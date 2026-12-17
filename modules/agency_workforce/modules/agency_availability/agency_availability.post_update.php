<?php

/**
 * @file
 * Post update functions for Agency Availability.
 */

declare(strict_types=1);

use Drupal\agency\Update\PermissionRename;

/**
 * Renames the hold grant to a readable permission string.
 *
 * Roles that held agency_availability.coordinate hold "coordinate agency
 * availability holds" instead. No other grant changes.
 */
function agency_availability_post_update_readable_coordinate_permission(): string {
  $changed = PermissionRename::move(
    \Drupal::entityTypeManager(),
    'agency_availability.coordinate',
    'coordinate agency availability holds',
  );
  if ($changed === []) {
    return 'No role held the earlier hold grant.';
  }
  return 'Moved the hold grant to "coordinate agency availability holds" on: '
    . implode(', ', $changed) . '.';
}
