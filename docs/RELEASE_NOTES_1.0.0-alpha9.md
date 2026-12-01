# Agency 1.0.0-alpha9 — release preparation

This candidate adds reusable commercial transactions, inquiry contracts and
personnel auditing. It is an alpha package; installing it does not transfer
an existing site's business authority or enable its adapters.

Inventory date: 2026-11-30. Source baseline: `1.x` at
`3b9b0a6aca4de9b8084e1fea8c72f0392d8b4f26`.
The previous tag is `1.0.0-alpha8` at
`902cf2264f805e45a18720b9aa682c3c299aef66`.
The seven changes below are merged into this candidate.

## Changes since alpha8

- Instruction dispatch commits retry claims and required evidence before
  transport. Expired send attempts cannot replace a newer sender's outcome.
  Deferred PostgreSQL commit failures preserve the original error and permit
  a clean retry on Drupal 10.6 as well as newer supported cores.
- Contact field conversion preserves current and historical values using
  Drupal's field column mapping. Writer exclusion and transactional rollback
  protect against partial conversion.
- Saved inquiry review and durable opportunity receipts use explicit
  authorization, storage, delivery-observation and required-evidence ports.
- Saved-receipt intake drafts preserve original receipt identity, reuse
  eligible inbound records and refuse missing claims. Ambiguous contacts
  cannot enter client activity histories.
- Pipeline transitions require the next configured active stage and an
  expected revision. Activity retries bind to the original input receipt.
  Failed commits clear cached observations of both opportunities and nested
  activities before another attempt.
- Agency Workforce collects protected personnel reads and role changes
  through Field Guard and minimized Audit Chain events. Host adapters supply
  audited permissions and subject resolution.
- Configured inquiry choices use source-language configuration, bounded
  label sanitization and the shared validation and saved-subject contract.

The compiled archive is in [CHANGELOG.md](../CHANGELOG.md). Behavior tracking:
[commercial workflows](https://www.drupal.org/project/agency/issues/3637787),
[workforce](https://www.drupal.org/project/agency/issues/3637792), and
[intake](https://www.drupal.org/project/agency/issues/3637793).

## Host adoption and upgrade

Require the exact released version and verify the lock's source reference
against its tag before changing callers. These adapters use host-supplied
entity definitions, permission checks, schema and evidence callbacks. They
do not replace a site's storage merely by being installed.

Activity append requires a host receipt table with non-null `request_key`
(varchar 64, primary key), `input_hash` (varchar 64) and `activity_id`
(integer) columns. Install it through the host's versioned update path before
using the adapter. Historical activities remain readable; a retry without
an original receipt is refused. Do not manufacture fingerprints from edited
historical activity values. See [pipeline writes](PIPELINE_WRITES.md).

The contact conversion adapter must be invoked through the host's qualified
update path. Preserve historical revisions and run the conversion outside
an existing parent transaction. Enabling or reinstalling modules is not a
substitute for a qualified data upgrade.

Provider delivery, site policy, identity sessions, payment execution and
document rendering remain explicit host integrations. The package does not
enable external invitation execution. Credential, availability and roster
remain unregistered. Authority cutover and legacy-module retirement remain
separate operations.

## Verification and limits

The merged changes passed the six supported core/database lanes: Drupal
10.6 / PHP 8.2, Drupal 11.3 / PHP 8.3 and Drupal 11.4 / PHP 8.4, each on
MySQL and PostgreSQL 16. PostgreSQL-specific transaction tests are required
on the PostgreSQL lanes and explicitly excluded on MySQL. Standards,
static analysis, changelog and attribution checks also passed.

Focused PostgreSQL proofs cover contact conversion (8 tests / 77 assertions),
inquiry review and receipts (14 / 219), saved drafts (9 / 224), pipeline and
activity writes (13 / 165), and configured Webform inquiry (3 / 39) on both
Drupal 10.6 and 11.4. These counts describe the merged implementation;
the preparation PR must independently pass its required checks.

A tag, Drupal.org release record, available Composer artifact and verified
host installation are separate release steps. This preparation establishes
none of them by itself and does not claim a completed product extraction.
