# Agency 1.0.0-alpha14 — release preparation

This candidate adds bounded commercial hygiene, tool request/query and private
search owners, plus the private-time transaction and durable retry boundary.
It follows alpha13 at `e215dc87f37f59dcb5da3ee3c9fbce12e104e7ba`.

Inventory date: 2026-12-01. Reviewed source tip: `b56168ec876d6156f7549dd2b6494a0cd798b3b3`.
The source includes merged hygiene #166, commercial integration #170 (including
#168 and #169) and private-time command sessions #171.

## Included changes

- Run bounded commercial hygiene with resumable checkpoints, current profile
  validation, private count projection and shared opportunity queue predicates.
- Execute bounded commercial tool requests through explicit credential, lock,
  storage and evidence adapters. Preserve persistent request budgets even when
  a mutation is denied. Complete transactions inside the denial boundary so
  deferred commit failures cannot bypass required denial evidence.
- Select private search results with bounded scans, current source metadata
  comparison and pagination after access checks. Refuse oversized backend
  responses or authorization withdrawal without disclosing partial results.
- List current commercial opportunities and billing checklist facts through
  installed mappings. Refuse stale or duplicate profile authority, changed
  assignment, client role or source records before returning private projections.
- Execute private-time commands with current authorization before retry lookup,
  actor/operation/key receipt scope and atomic domain, evidence and receipt
  persistence. Validate exact JSON replay before commit, preserving float types
  and rolling back unsupported receipt shapes. Nested results remain provisional
  until the caller completes its outer transaction.

Behavior records: [commercial workflows](https://www.drupal.org/project/agency/issues/3637787),
[private search](https://www.drupal.org/project/agency/issues/3637788),
[engagement and time](https://www.drupal.org/project/agency/issues/3637791).
See the compiled [changelog](../CHANGELOG.md) and integration documentation in
[Agency Commercial](../modules/agency_commercial/README.md) and
[Agency Engagement](../modules/agency_engagement/README.md).

## Adoption and verification

Supply explicitly installed storage, current authority, transaction-compatible
locks and required evidence adapters. Default refusing ports and installed
record authority remain unchanged. No entity provider is registered or migrated.

Portable commercial query coverage passes 9 tests / 71 assertions on PostgreSQL
with Drupal 10.6 and 11.4 and on MySQL with Drupal 11.4. Private-time coverage
passes 8 / 120 on both PostgreSQL versions and 7 executed / 110 on MySQL, with
one explicit PostgreSQL-only deferred-constraint skip. The authority-drift and
receipt-replay findings were reproduced before correction. Retained host source
coverage passes commercial pipeline 41 / 1,281, private search 10 / 145 and
private time 79 / 3,722. These results do not replace archive qualification.

All six supported core/database lanes passed on the integrated source head
`35cdacecb8bc96e1d79ceee014059c699d42e976`. The same matrix, standards, static
analysis, changelog and attribution checks must pass on this preparation commit. Tag that exact
verified commit, compare the downloaded Composer archive with it, then qualify
the host integration before adopting the package.

This alpha does not complete extraction or transfer production authority.
Agency owns invoice creation and lifecycle; Moneta and replaceable payment
engines own execution and settlement. No payment engine is required by these
commercial or private-time boundaries.
