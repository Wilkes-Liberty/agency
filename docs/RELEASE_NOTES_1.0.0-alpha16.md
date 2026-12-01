# Agency 1.0.0-alpha16 — release preparation

This candidate adds current client-grant reads and minimized invitation status,
and corrects proposed time source contracts. It follows alpha15 at
`b99e36192e352e3cbf5c20d92c33d78e0ff456a8`.

Inventory date: 2026-12-01. Candidate source tip:
`631d5b35f5d3ebe7ba01d2274351596d2c785f23`. Time-contract correction #177
is merged. Client access reader #178 must merge before this preparation merges.

## Included changes

- Read current client grants through explicit installed-table and host-policy
  adapters. Bind the intended UID, compare issuer and subject as exact bytes,
  and evaluate qualifying active grants without letting a historical denied
  grant mask an eligible profile. Production reads exclude simulation records.
- Refuse caller snapshots that can hide an independently committed revocation.
  Reads require autocommit or PostgreSQL READ COMMITTED; nested MySQL scopes
  refuse without committing or rolling back the caller's transaction.
- Preserve the existing minimized, subject-only invitation display contract.
  Classification does not authenticate, consume an invitation or grant access.
- Correct unregistered time contracts to integer seconds and revisionable
  sessions. Preserve internal engagements without organizations, exact frozen
  statement sources and challenge receipts, and contributor-wide timer rules.

Canonical behavior records:
[client access](https://www.drupal.org/project/agency/issues/3637790) and
[engagement/time](https://www.drupal.org/project/agency/issues/3637791).
See the compiled [changelog](../CHANGELOG.md),
[engagement module](../modules/agency_engagement/README.md) and
[time transfer contract](TIME_TRANSFER.md).

## Qualification and adoption

Four review findings were reproduced before correction: stale snapshots,
case-insensitive identity matches, UID confusion and historical grant ordering.
Nine portable cases pass 54 assertions on Drupal 10.6 with PostgreSQL 16 and
Drupal 11.4 with PostgreSQL 16 and MySQL 8.0. PHP standards pass. The corrected
retained host suite collects 165 cases and passes 3,205 assertions; its four
external cases run separately and pass 94 assertions against a fresh disposable
identity service, without skips. The ontology contract suite passes 12 cases
and 382 assertions on Drupal 10.6 and 11.4. These are source qualification
results. The complete supported matrix, required checks and review must pass
on the final preparation commit; its downloaded Composer archive must then
match that exact commit and pass applicable host qualification before adoption.

Host identity binding, current account/profile policy, simulation qualification
and external transport remain explicit adapters. This release registers no
client-access, engagement or time provider, changes no storage authority and
activates no host module. It does not complete extraction or establish production
acceptance. Agency owns invoice creation and lifecycle; payment execution and
settlement remain replaceable engine responsibilities. These readers require
no payment engine.
