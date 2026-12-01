# Durable operating schedules

`OperatingRunScheduler` persists occurrences produced by `OperatingSchedule`.
It is explicitly constructed with the current clock, a queue table, a cursor
table and transaction-scoped scheduler/seat lock adapters. It does not enable
cron, select routines or provide configuration UI. The host reads its current
enablement policy and supplies the configured routines to `tick()`.

The queue layout follows [Operating run queue](OPERATING_RUN_QUEUE.md). The
cursor table has a primary integer `id` and integer Unix-time `through`; row 1
belongs to this scheduling partition. Queue, cursor and locks must use the same
connection and authorization partition. A separate tenant requires separately
scoped tables and lock namespaces, not caller-selected table names.

All schedulers must use the same exclusive scheduler lock. Seat locks must be
shared with queue claim writers. The scheduler obtains its global lock first,
then all supported seats in sorted order, including former seats of reassigned
routines. It reads the current locked cursor, even
inside a caller transaction that previously established a snapshot.

First activation considers the current minute only. Catchup is bounded to eight
days; older unenumerated intervals receive one skipped gap marker per routine.
The latest occurrence is queued and older ones are explicitly skipped. Only
unclaimed queued work is coalesced; running leases and their evidence remain
unchanged. The queue's unique routine/instant key prevents duplicate work.

Queue changes and the cursor advance commit in one transaction. A failed insert,
lock or commit leaves neither partial work nor an advanced cursor. Repeated
polls and clock rollback preserve existing records. The owned scope completes
before returning, including the no-work path; an enclosing caller transaction
still owns final commit/rollback. Schedule validation applies even on repeated
polls. Claim, execution, operator review and business approval remain separate.
