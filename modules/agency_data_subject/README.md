# Agency Data Subject Operations

Locates, exports and erases one person's commercial contact data in one
tenant, with a receipt for every operation. Enabling the module changes no
records and grants no access.

- Service: `agency_data_subject.operations`
- Drush: `agency:data-subject:locate`, `agency:data-subject:export`,
  `agency:data-subject:erase` (dry run unless `--execute`)
- Permission: **Perform data-subject operations** (restricted)
- Legal holds: `agency_data_subject.settings:legal_holds`, or replace the
  `agency_data_subject.legal_holds` service
- Receipts: `agency_data_subject_receipt`, appended to Audit Chain on the
  `agency_data_subject` channel

Every command needs `--tenant=<uuid>` and `--operator=<uid>`. User 1 is
refused.

Version 1 covers commercial contacts and their derived-phone ledger. See
[Data-subject operations](../../docs/DATA_SUBJECT_OPERATIONS.md) for matching,
redaction values, holds, receipts and what is not covered.

