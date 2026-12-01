# Quarantine receipt ownership

`agency_intake/QuarantineReceipts` operates on an explicitly mapped, installed
SQL content entity. No schema, route, permission or default service is enabled.
The mapping supplies base-table fields for draft, quarantine state and timestamp.
Existing identifiers and original timestamps remain authoritative.

Call `classify()` inside the entity save transaction. New receipts and completed
drafts may enter quarantine from current policy and verified suspicion facts.
Edits lock and reload the stored receipt; submitted state cannot release it or
replace its timestamp. The host verifies proxy signatures and supplies policy.

`release()` requires a current permission callback and its own transaction. Its
conditional SQL update serializes competing releases. It reloads the released
receipt, creates local action intent and writes required evidence before commit.
Callbacks share this connection, must throw on failure and must not send remote
work. An unavailable evidence writer is a failure, not an optional no-op.
Duplicate release returns false. Drafts and non-quarantined rows cannot release.
A failed write or deferred commit rolls back receipt, intent and evidence and
resets the entity cache. Mail ownership and delivery remain outside this writer.

Nine real entity/SQL tests cover forged edits, draft completion, current denial,
replay, evidence rollback, independent writer locks, enclosing transaction refusal
and failed PostgreSQL commit recovery. Draft cycles preserve the original
classification and timestamp. The eight portable cases are required on all
supported CI lanes; deferred constraints are additionally required on
PostgreSQL. Existing commercial transaction callers retain their API through
`IntakeTransaction`, which delegates to the shared base `TransactionScope`.
