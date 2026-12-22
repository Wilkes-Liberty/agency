# Outbox receipt storage

`agency_intake/OutboxReceipts` owns SQL intent persistence and attempt fencing
for an explicitly supplied existing table. It installs no schema or service;
the default outbox hatch remains unavailable. It does not confer tenant or
business authority.

Call `record()` inside the source receipt transaction with server-owned metadata.
The unique submission/action pair and idempotency key preserve the first input;
a repeated insert never changes its subject, actors or request type. A rollback
of that source transaction also rolls back the intent.

After commit, `OutboxActions` loads current source eligibility and policy through
a host prepare callback before claiming. `claim()` refuses an enclosing
transaction, an unexpired lease or a stale state/attempt. Its returned snapshot
contains the new attempt and must replace the pre-claim snapshot. `finish()`
compares that exact state/attempt; false means the caller lost ownership and
must not overwrite or retry the newer worker's outcome. Database failures throw.
`OutboxActions` fences transport outcomes: succeeded submission, queued retry
after definitive failure, dead terminal denial and pending_reconcile recovery
after uncertain or interrupted work. A lease alone cannot make an external mail
send safe to replay; vendor credentials stay on the host.

After an effect returns, a failure to validate or save its outcome propagates
to the caller. The coordinator never issues a second write to queue a retry.
If completion did not persist, the receipt stays `running`. When the lease
expires, the host's prepare callback must route interrupted mail to
`pending_reconcile` unless it can prove a resend is safe. A drain continues
with independent actions while that receipt awaits recovery.

The table preserves these existing columns:

| Column | Contract |
| --- | --- |
| submission_uuid, action | varchar(128), varchar(32), composite primary key |
| submission_id | positive integer source record ID |
| idempotency_key | unique varchar(192), submission UUID plus colon plus action |
| request_type_id | varchar(128), opaque host mapping; no provider logic |
| actor_uid, effective_uid | nonnegative integers fixed at enqueue |
| state | varchar(32), initially queued |
| attempt | integer, initially zero, incremented atomically on claim |
| available | integer timestamp, initially zero |
| result_ref, last_error_class | varchar(255), initially empty; identifiers and bounded error codes only |

Due selection includes queued/running rows whose timestamp has arrived. Claims
lease for 180 seconds; completion sets a 300-second retry interval. Terminal
succeeded/dead/pending_reconcile rows do not enter due selection. The host owns
manual reconciliation; this store has no automatic uncertain-delivery reset.

Seven real SQL cases cover original-input preservation, independent actions,
receipt rollback, premature dispatch refusal, competing connections, lease
expiry, stale completion, terminal exclusion, visible persistence failures and delimiter collision refusal.
They pass on Drupal 11.4 and 11.5 with PostgreSQL. Removing completion fencing
makes both stale-outcome tests fail. All seven cases are required in each supported
CI lane, including MySQL.

`OutboxActions` adds coordinator proofs for submitted delivery without replay
duplicates, definitive-failure retry, terminal denial without an effect,
uncertain and interrupted recovery without a second effect, drain isolation,
contended locks, future availability and prepare-null quarantine skips. Those
cases are required alongside the receipt-storage suite. Host Webform presentation
and JSM gateways remain adapters; this package still installs no outbox hatch.
