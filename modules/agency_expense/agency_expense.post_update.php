<?php

/**
 * @file
 * Post update functions for Agency Expense.
 */

declare(strict_types=1);

use Drupal\user\RoleInterface;

/**
 * Replaces the earlier expense grant with the record grant.
 *
 * The earlier grant authorized recordExpense only. Roles that held it keep
 * that ability under the record grant. The review grant is new authority
 * and is not added; grant it explicitly.
 */
function agency_expense_post_update_record_grant_replaces_coordinate(): string {
  $changed = [];
  $roles = \Drupal::entityTypeManager()->getStorage('user_role')->loadMultiple();
  foreach ($roles as $role) {
    if (!$role instanceof RoleInterface
      || !$role->hasPermission('coordinate agency expenses')) {
      continue;
    }
    $role->revokePermission('coordinate agency expenses');
    $role->grantPermission('record agency expenses');
    $role->save();
    $changed[] = $role->id();
  }
  if ($changed === []) {
    return 'No role held the earlier expense grant.';
  }
  sort($changed);
  return 'Replaced the earlier expense grant with the record grant on: '
    . implode(', ', $changed) . '.';
}
