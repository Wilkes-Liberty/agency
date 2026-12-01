# Mapped commercial record edits

`agency_commercial/RecordEdits` owns ordinary revision-checked edits over an
explicit installed type-to-editable-field map. It installs no entity, schema,
route, service or authority. Host mappings and callbacks are trusted configuration,
never request input. The existing type, record ID, UUID and revision history remain
owned by their installed storage.

`update()` starts a transaction, locks the current base row and loads unchanged
storage before checking the revision token. It checks current operator or agent
policy on that locked record, validates every proposed field against the map,
and then invokes the guarded persistence callback with the operation and reason.
The callback must save through the full record invariant boundary and write
required evidence using this connection. It must throw if either fails. It must
not make external requests. The caller cannot bypass a guard by selecting a new
operation name: ordinary edits use only `edit` or `agent_edit`.

A root operation completes its database commit before returning. A nested edit
joins the caller's transaction; returning does not make it durable. The caller
must finish that root before reporting success. Failed writes clear the observed
record cache. Every root completion clears it, including a committed root after
a caller rolled back a savepoint.
The supported transaction helper also recovers a failed deferred PostgreSQL
commit without swallowing the original error. `lock()` requires an enclosing
transaction and never presents a nontransactional read as writer exclusion.

Ten real SQL/revision cases cover history preservation, stale tokens, current
permission denial for both actor modes, protected fields, missing/unmapped
records, required evidence failure, deferred commit recovery, independent writer
exclusion, enclosing rollback and savepoint rollback followed by root commit. The deferred-constraint case is PostgreSQL-only;
the remaining cases must execute on every supported database/core lane.

The installed host retains field definitions, its editable-field list, ordinary
and machine authorization, attribution and identity guards, reference validation,
revision reason/actor metadata and its audit adapter. Pipeline conversion,
signed-document decisions and invoice/billing composition are separate
responsibilities. This change does not claim their extraction is complete.

Locked reads clear persistent entity cache before loading current storage, so
current authorization cannot be evaluated against a pre-lock cached record.
The regression changes both the stored base and revision values and refuses
the attempted edit without creating evidence.
