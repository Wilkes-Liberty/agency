# Agency 1.0.0-alpha13 — release preparation

This candidate corrects alpha12 billing revocation and adds the signed billing,
conversion-preparation and durable operating compositions. It follows alpha12
at `34c2a512c566e0f209028857cb4b31ea01c47a54`.

Inventory date: 2026-12-01. Reviewed source tip:
`f63bc37fd20de9f8f3e3fd9fd588f5412d93c926` (#165), including the earlier
billing integration #160 and conversion preparation #161. All six supported
core/database lanes passed on the reviewed integration head
`5c9e832dd04709aeea17fa0971cb48d0686de972` before merge.

## Included changes

- Permit billing revocation with opportunity ID zero when the operator has not
  selected evidence. Current reviewer and subject permission remain required;
  approval still needs positive opportunity identity and current evidence.
- Compose signed-document qualification, current billing review reads, exact
  approval binding and machine collection eligibility through mapped adapters.
  Conversion preparation locks and reloads the current identity, unique profile,
  signed document and readable private file before preparing the exact receipt.
- Own durable operating claims, bounded context reads, immutable draft results,
  retries and operator review dispositions. Current locking reads prevent a
  MySQL caller's old snapshot from replacing a live lease or changing a reviewed
  result. Required evidence joins the same transaction.
- Schedule queue occurrences and cursor advancement atomically with bounded
  catchup. Stable locks for all supported seats exclude claims during routine
  reassignment. Live claims survive coalescing; every owned transaction completes
  before success, including no-work and exact-retry branches.

Behavior tracking: [commercial workflows](https://www.drupal.org/project/agency/issues/3637787).
See the compiled [changelog](../CHANGELOG.md),
[billing reviews](BILLING_REVIEWS.md),
[conversion preparation](CONVERSION_PREPARATION.md),
[operating queue](OPERATING_RUN_QUEUE.md),
[operating reviews](OPERATING_RUN_REVIEWS.md) and
[scheduler](OPERATING_RUN_SCHEDULER.md) integration contracts.

## Adoption and verification

Use explicit installed storage, current authorization and transaction-compatible
lock/evidence adapters. Conversion source fencing requires PostgreSQL READ
COMMITTED or MySQL SERIALIZABLE, as documented in its integration contract.
Default refusing hatches and installed record authority remain unchanged.

The corrected operating suites pass 25 executed tests / 181 assertions on each
PostgreSQL floor, with two MySQL-only skips, and 20 / 157 on each MySQL floor,
with seven PostgreSQL-only skips. The two stale-snapshot regressions and the
former-seat lock regression failed before correction. Billing reviews pass
17 / 95 on each PostgreSQL floor; conversion preparation passes 8 / 109 there.
The retained host operating suite passes 17 / 158 against the corrected source.
These source results do not replace downloaded-archive qualification.

All six core/database lanes, standards, static analysis, changelog and
attribution checks must pass on this preparation commit. Tag that exact verified
commit, then compare the installed Composer archive with it and run the host
qualification before changing the host pin.

Hygiene review and subsequent tool-request extraction are separate follow-ups.
This alpha does not complete extraction, transfer production authority, issue
merchant invoices or execute payments. Agency owns invoice lifecycle; Moneta
and replaceable payment engines own execution and settlement.
