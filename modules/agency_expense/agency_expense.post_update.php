<?php

/**
 * @file
 * Post update functions for Agency Expense.
 */

declare(strict_types=1);

use Drupal\agency\Update\PermissionRename;

/**
 * Replaces the earlier expense grant with the record grant.
 *
 * The earlier grant authorized recordExpense only. Roles that held it keep
 * that ability under the record grant. The review grant is new authority
 * and is not added; grant it explicitly.
 */
function agency_expense_post_update_record_grant_replaces_coordinate(): string {
  $changed = PermissionRename::move(
    \Drupal::entityTypeManager(),
    'coordinate agency expenses',
    'record agency expenses',
  );
  if ($changed === []) {
    return 'No role held the earlier expense grant.';
  }
  return 'Replaced the earlier expense grant with the record grant on: '
    . implode(', ', $changed) . '.';
}
