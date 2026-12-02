# Native activity commands

Status: native append, current-policy replay and operator correction are
implemented for explicit adapter composition. The default pipeline write guard
continues to refuse; no route, role or business writer is enabled by this code.
The refusal cases below were recorded before implementation.

## Required behavior and refusal cases

- Append is the only ordinary creation path. The exact Activity object must own
  a one-use command permit; direct saves, unrelated objects and recursive
  callback saves refuse. A composition can dispatch Opportunity and Activity
  guards without exposing either command's permit to the other.
- Exactly one opportunity or client parent is required. Resolve ID/UUID and
  current access independently; an opportunity belongs to the configured tenant.
  Parent references do not confer profile or private relationship access.
- Recorder and owner bind to verified current identity on append. Corrections
  preserve parent, recorder, creation time, request and intake attribution;
  require current operator permission, a nonblank reason and the selected VID.
  Agents cannot use correction to rewrite prior activity history.
- Native kind and bounded epoch seconds retain their own storage contract.
  Required kind, nonblank summary and metadata validation precede persistence;
  preserve valid negative/zero epoch values and full summary capacity.
- Request keys stay actor-bound, and a retry must match the original input
  receipt. Deny mismatched payload, replaced actor identity, missing/orphaned
  receipts and unavailable original records. Reauthorize replay under current
  policy; a receipt never grants access or recreates missing history.
- Qualify retry compatibility with copied original receipts before host caller
  replacement. The existing host API hashes its original field names and value
  shapes; renaming those inputs before hashing would silently change identity.
  Do not regenerate historical hashes from current or corrected record values.
- Serialize competing requests on both supported SQL drivers. The existing
  mapped ActivityAppend uses a PostgreSQL advisory lock and is not by itself a
  native cross-driver implementation. Any temporary claim must remain inside
  the command transaction and disappear on failure; never commit a placeholder.
  Use receipt-before-record ordering for replay and correction. Opportunity
  parents are locked after the activity; larger composed commands must qualify
  their own lock ordering and retry behavior.
- Evidence, receipt, activity revision and shared identity reservations commit
  together and participate in caller rollback. Refuse transaction replacement,
  late identity or stored-row mutation and evidence failure. Cleanup faults
  cannot turn an already committed operation into an apparent failed append.

## Implementation boundaries

Use the existing agency_activity_request receipt schema and shared identity
storage, rather than a second activity owner or a reconstructed input receipt.
Reuse commercial transaction/storage helpers. Preserve provider ownership and
avoid a new default service, route, role, authority transfer or CI job.

The installed journey covers the actual scalar and form input shapes, copied
legacy history and receipts, replay, mismatched payload, parent access, stale
correction and rollback on both SQL drivers. Explicit [stage movement](NATIVE_STAGE_WRITES.md)
now composes these commands; conversion and host caller transfer remain
separate unfinished work.

## Input and receipt compatibility decision

Retain the published ActivityAppend command names (`opportunity`, `client_user`,
`type`, `summary`, `occurred_at`, `external_reference`) while translating into
native Opportunity/Activity storage. These are command inputs, not a transfer
of the host entity provider. Hash the original top-level sorted input before
translation, preserving scalar and field-item form shapes and the existing
actor-ID/request key. Recheck the recorder UUID and tenant on replay so numeric
actor reuse cannot inherit another identity's receipt. New/changed summaries
retain the existing 2000-character command limit; storage/migration capacity
remains independent and no existing history is truncated.

Use a provisional receipt row inside an insertion savepoint owned by the whole
command transaction. A competing duplicate insert waits on the same primary
key; after savepoint rollback it reads and authorizes the winning receipt.
A committed activity_id=0 is an error, never an adoptable claim. Completion
updates only this command's exact key/hash/zero locator. Verify the final receipt
again after every callback. This mechanism adds no table or long-lived lock.

## Explicit composition and qualification

Construct `ActivityRecords` with the same database, entity manager, current
account and tenant identity as the qualified host writer. Supply current record
and independent parent policies, metadata checks and required same-database
evidence. Callbacks must not commit, replace the connection or perform external
effects. Install `PipelineWriteGuards` with the exact OpportunityRecords and
ActivityRecords instances; it dispatches without sharing either write permit.
Enabling the module alone does not make that composition.

`append` keeps the original actor/request fingerprint. A matching receipt loads
and authorizes the existing current activity; it does not append a new revision
or repeat evidence. A correction requires the selected revision and a nonblank
operator reason. Parent, recorder, creation time, request and attribution remain
protected. Copied activities have no owner tuple: preserve that absence rather
than infer a historical owner. Partial identity tuples refuse.

The installed workflow includes actual legacy SourceRecord history and receipt
copy followed by native replay/correction, a retained predecessor mutation,
late SQL/evidence failures and caller rollback. An independent connection also
competes for a provisional receipt through commit and rollback. That last check
qualifies receipt serialization on PostgreSQL and MySQL; it is not a pair of
complete concurrent host commands or a production writer-fence qualification.
Current policy callbacks and deployment-specific composition remain the host's
responsibility. Selected prior history is protected; arbitrary unrelated SQL
changes by privileged code are outside this command's verification scope.
