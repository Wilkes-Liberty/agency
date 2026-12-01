# Durable operating-run queue

`OperatingRunQueue` owns durable claim, disclosed-context binding, bounded draft
completion and failure retry through an explicitly constructed queue composition.
It does not activate the default `OperatingRunsInterface` hatch. Model execution,
source projection, credential policy, transport and scheduling remain independent
adapters. Successful recommendations do not execute commercial actions.

Supply the installed queue table, current clock, current authorized credential
adapter (`seat` plus positive integer `id`), a transaction-scoped seat lock and
required local evidence. The seat lock must serialize all claims and mutations
for that seat on the same database connection. A process-local or expiring lock
is insufficient. The callback must throw if it cannot acquire the lock. Required
evidence must join that connection's transaction and throw on failure.

The table is one authorized installation/tenant partition, not an unfiltered
multi-tenant table. Separate tenants require separately scoped tables and lock
namespaces; a caller-supplied tenant identifier must never select that scope.
The current credential adapter is checked again after the seat lock is acquired.
Installing this class does not grant a seat or create a credential.

The existing SQL contract has integer `id` (primary key), `attempts`, `claimant`,
`context_reads` and integer time fields `scheduled_at`, `available_at`,
`lease_until`, `finished_at`, `created`, `changed`; string fields `routine`,
`seat`, `status`, `failure_code`; 64-character `lease_hash`, `context_hash`,
`result_hash`; and a nullable text `draft`. Initial status is `queued`, counters
and lease/completion times are zero, and hashes/failure code are empty. The
scheduler owns a unique (`routine`, `scheduled_at`) occurrence key. Additional
operator review fields may coexist and are not rewritten by this writer.

One live claim per seat is allowed. Leases are random 256-bit values; only their
hash is stored. Attempts are bounded to three, leases last 600 seconds, and
failure retry uses exponential delay. Old leases and other credentials cannot
acknowledge a reclaimed attempt. Four reads may bind one bounded source context;
a result must match that context and the portable draft schema. Exact result or
failure acknowledgement retries do not create duplicate evidence.

Every owned transaction/savepoint completes explicitly before returning a lease,
context or acknowledgement, including no-work and exact-retry branches. A failed
commit propagates and rolls back; an enclosing caller transaction still owns the
final outcome. No queue or evidence write escapes that outer rollback boundary.
The tests use actual SQL rows, required evidence faults, deferred commit failure
and an independent competing lock holder. The host suite remains responsible for
its current roles, audit adapter, source projection and operator review UI.

All claim-state and owned-run reads are current locking reads. A MySQL caller
transaction may have established an older REPEATABLE READ snapshot; that snapshot
must not replace a newly claimed lease, repeat terminal-expiry evidence or change
a completed/reviewed result. The active check uses a locked existence query,
not a snapshot count. PostgreSQL may reject conflicting higher-isolation
transactions with a serialization failure; callers must retry the complete
transaction rather than reuse a failed scope.
