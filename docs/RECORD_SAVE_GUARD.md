# Commercial storage save guard

`RecordSaveGuard` applies commercial invariants from the installed entity
storage presave path, including direct API/import saves. It does not install a
service or schema. Construct it with explicit entity-type/kind mappings and
current authorization, validation, parent access, revision-reason and required
evidence adapters.

Invoke it inside the entity storage transaction. For an existing entity it
locks the installed base row, clears cached snapshots and reloads current
storage. Both the stored and proposed record must pass current authorization.
The loaded revision must match current storage; every existing revisionable
record receives a new revision even when the direct caller did not request one.
UUID and creation time are immutable across ordinary saves.
Missing SQL storage and missing mapped rows refuse.

Contact email normalization and merged-contact tombstones, receipt-owned
attribution, protected opportunity/client/document fields, controlled activity
creation and reasoned operator corrections are guarded regardless of entry
point. Opportunities cannot reference missing or merged contacts; their rows
are locked and refreshed. Current activity parent access remains an explicit
adapter. Required evidence must use the same transaction and throw on failure.

The operation and draft actor arguments are trusted adapter state, never entity
fields or request input. Keep that context scoped to the guarded save and clear
it afterward. Shape validation does not grant permission to bypass these guards,
and a trusted transition/conversion context is not an external authorization
mechanism. The host retains its Field Guard, current identity, record policy and
Audit Chain integration.

`CommercialRecordSaveGuardTest` invokes actual entity-storage saves through a
synthetic presave hook. It checks current/stale access, revision preservation,
immutable identity, controlled fields, receipt attribution, tombstones, activity
corrections, parent denial, required-evidence rollback and independent writers.
The current-read regression updates both stored base and revision values; it
fails when a locked read is allowed to reuse its prior persistent cache.

Transition contexts exempt only an opportunity stage. Conversion exempts only
the opportunity win/document fields and the linked contact client identity. Other
protected fields keep their comparisons, regardless of the operation label.
