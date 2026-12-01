# Agency 1.0.0-alpha15 — release preparation

This candidate adds private-time entry reads, signed-document state and leases,
and a durable local client-request journal. It follows alpha14 at
`be1e30748780a5ee2c81ea32def9dba55688d833`.

Inventory date: 2026-12-01. Reviewed source tip: `25a6c93e51d2424f440f74e12f3819743ec9d90f`.
The source includes merged private-time reads #173, signed-document state #174
and client request journal #175.

## Included changes

- Read current or historical private-time entries through explicit installed
  entity and field mappings. Revalidate current contributor authority and the
  selected historical revision before returning a private projection. Require
  an owned, explicitly configured MySQL transaction; preserve qualified nested
  PostgreSQL reads.
- Perform signed-document compare-and-set transitions and attach leases on
  explicitly mapped PostgreSQL or MySQL storage. Preserve database-clock expiry,
  live-lease exclusion and terminal slot release. Restrict supplemental writes
  to evidence fields. Callers still authenticate the actor and lease holder.
- Prepare immutable client requests with current authority, exact typed JSON
  retries and atomic required evidence. Inspect minimized local state and cancel
  by expected revision. Keep denial and its durable evidence intent together
  when evidence delivery fails; propagate transaction-wide loss for retry.

Behavior records: [client access](https://www.drupal.org/project/agency/issues/3637790),
[engagement and time](https://www.drupal.org/project/agency/issues/3637791),
[workforce](https://www.drupal.org/project/agency/issues/3637792).
See the compiled [changelog](../CHANGELOG.md),
[Agency Engagement](../modules/agency_engagement/README.md) and
[Agency Workforce](../modules/agency_workforce/README.md).

## Adoption and verification

Supply explicitly installed storage mappings, fresh authorization and required
transaction-compatible evidence adapters. These primitives register no entity
provider and transfer no stored-record authority. The client journal does not
implement external dispatch, issuer/subject acceptance or per-read entitlement
ceremonies. Protected file storage, scanning and signed attachment remain
required caller integrations.

Private-time reads pass 10 tests / 108 assertions on PostgreSQL with Drupal
10.6 and 11.4, and nine executed / 100 on MySQL with one PostgreSQL-only skip.
Signed-document state passes eight / 39 on all three local lanes. The client
journal passes 13 / 66 on MySQL and 12 executed / 58 on both PostgreSQL versions,
with the InnoDB-only deadlock case explicitly skipped there. Historical drift,
transaction isolation, lost transactions and exact decimal retry regressions
were reproduced before correction.

Retained host source coverage passes private time and copy fences 85 / 3,863,
signed documents 21 / 300 and client access 165 / 3,205. The client suite has
four external-service cases that also pass separately against a fresh disposable
identity service: four / 94, with no skips. Its local installed probe passes 17
checks with external execution disabled. These are source qualification results,
not downloaded-archive or production acceptance.

All six supported core/database lanes passed on integrated source head
`82ed37eb947d45353bc979fcefa3df4c89219443`. The full matrix, standards,
static analysis, changelog and attribution checks must also pass on this
preparation commit. Tag that exact
verified commit, compare the downloaded Composer archive with it, then qualify
the host integration before adopting the package.

This alpha does not complete extraction. Agency owns invoice creation and
lifecycle; Moneta and replaceable payment engines own execution and settlement.
These primitives do not require a payment engine.
