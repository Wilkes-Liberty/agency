<?php

/**
 * @file
 * Post update functions for Agency Roster.
 */

declare(strict_types=1);

use Drupal\agency\Update\PermissionRename;

/**
 * Renames the roster grant to a readable permission string.
 *
 * Roles that held agency_roster.coordinate hold "coordinate agency roster"
 * instead. No other grant changes.
 */
function agency_roster_post_update_readable_coordinate_permission(): string {
  $changed = PermissionRename::move(
    \Drupal::entityTypeManager(),
    'agency_roster.coordinate',
    'coordinate agency roster',
  );
  if ($changed === []) {
    return 'No role held the earlier roster grant.';
  }
  return 'Moved the roster grant to "coordinate agency roster" on: '
    . implode(', ', $changed) . '.';
}
