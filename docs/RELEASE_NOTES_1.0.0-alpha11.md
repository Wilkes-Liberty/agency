# Agency 1.0.0-alpha11 — release preparation

This candidate adds mapped account, commercial record, intake receipt and payment-outcome owners
without transferring installed storage authority. It follows alpha10 at
`ec64b926224796159de679c557f9c2ea57cb571c`.

Inventory date: 2026-12-01. Combined reviewed source candidate:
`28b1a432865d23693a3adb4aedb36394fcf9c1fc`.
This preparation includes the reviewed current-read and storage-guard corrections
from #145, #146 and #148 on the merged #149 baseline.

## Included changes

- AccountNumbers issues immutable account numbers through current permission,
  subject eligibility, prefix and required-evidence adapters. Actor/request keys
  bind to their original subject, including retries and legacy registration.
  Issuance preserves prior revisions; ordinary saves share the subject row lock.
- RecordEdits owns ordinary revision-checked edits; OpportunityConversion owns
  atomic win identity and contact linkage through current signed-document,
  identity and account adapters. Exact retries retain their original receipt.
- RecordValidation checks mapped field constraints, owner/reference policy and
  provider metadata. RecordSaveGuard applies invariants to direct storage saves,
  creates new revisions automatically, and limits controlled-field exceptions
  to the fields and entity kinds owned by each operation.
- Locked account, record, conversion and pipeline reads refresh entity cache
  before current-state checks; activity retries reauthorize the current record.
- OutboxReceipts owns mapped durable receipt metadata, due selection, claims,
  attempt identity and compare-and-set completion. Delivery credentials,
  provider payloads and external transport remain adapters. Dispatch cannot
  cross an open caller transaction.
- QuarantineReceipts preserves stored classification through edits and draft
  cycles. Release requires current authorization and transactional intent and
  evidence; a failure leaves neither partial release nor false success.
- InstructionOutcome defines bounded commercial results independently of a
  payment engine's wire format. Payment/MonetaResponse translates Moneta's
  existing protocol; legacy response APIs retain compatibility. Agency owns
  merchant invoice lifecycle while payment engines own execution and settlement.
  This release does not implement invoice issuance or transfer existing invoices.

Behavior tracking: [commercial workflows](https://www.drupal.org/project/agency/issues/3637787)
and [business intake](https://www.drupal.org/project/agency/issues/3637793).
The compiled changes are in [CHANGELOG.md](../CHANGELOG.md).

## Adoption and verification

These are explicitly constructed owners, not replacement runtime services.
Install the documented mapped tables and wire current authorization and required
evidence on the same database connection. Preserve installed identity, field
permissions, document access and existing financial authority. See the
[commercial module contract](../modules/agency_commercial/README.md),
[outbox receipts](OUTBOX_RECEIPTS.md), [quarantine receipts](QUARANTINE_RECEIPTS.md)
and [instruction dispatch](INSTRUCTION_DISPATCH.md).

Account and pipeline storage suites pass 31 tests / 365 assertions on both
Drupal 10.6 and 11.4 PostgreSQL. Ordinary edits pass 10 / 87, conversion 11 / 149,
validation 10 / 82 and storage guards 10 / 195 on both floors. Outbox receipts
pass seven / 32 and quarantine receipts nine / 72 on both floors. Normalized
dispatch and existing policy compatibility pass 24 / 115 on 11.4; the dispatch
floor passes 10 / 64 on 10.6. Relevant existing host suites and installed intake
and evidence probes pass against named source candidates, including the complete
host pipeline at 38 / 1,224. Those results are not released-archive adoption.

All six supported core/database lanes, standards, static analysis, changelog
and attribution checks must pass on preparation. Verify the released Composer
archive against the exact tag and rerun host integration before adopting new
classes. Publication, archive installation and production deployment are
separate operations. This remains an alpha package, not completed extraction.
The follow-on receipt-derived record writer, full billing review extraction and
merchant invoice issuance are not included in this preparation commit.
