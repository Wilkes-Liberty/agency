# Shared identities during rollback overlap

`SharedIdentityAllocator` reserves IDs and revision IDs across explicitly
configured source and target tables. For contacts split between commercial
people and Organizations, configure both populations and the legacy contact
store in one space. Include every historical revision table, not only default
revisions. A statement/invoice serial namespace can use a separate space.

Trusted installation code supplies each space's `domain`, `owners` and
`id` / `revision` maps (`table => column`). The default service has no enrolled
space. Enrollment requires a verified host writer fence covering all source
and target writers, including independent processes and raw SQL. Declaring
column names does not establish that qualification.

Call `reserve(domain, generation, state, space, kind, owner, uuid, operation)`
inside the same root transaction as the corresponding authorized business
write. `kind` is `id` or `revision`; use a new operation key for each new
revision. Current authority, all-writer exclusion and the shared authority-row
lock are required even for retries. The returned number is provisional until
root commit. An identical retry returns the retained number; a changed owner
or namespace definition refuses. Removed records do not free their reserved
numbers. Root rollback removes both reservation and business write. The helper
does not select or classify a contact, save records, grant access or transfer
authority. All native and source writers must participate before cutover; this
helper alone does not qualify CRM migration or rollback.

## Ordinary entity writers

`SharedIdentityStorage` is an opt-in SQL handler for every source and target
entity in a shared space. Select it through trusted entity definitions, with
`agency_shared_identity` containing `domain`, `space`, `owner` and the allowed
`states`. Install the changed definition before writing. The default allocator
has no enrolled spaces and refuses writes. Include all root and revision tables
in the allocator definition, including historical rows and every population.

Each save locks current domain authority and the existing head, rejects stale
revisions or changed identity, and reserves a new revision before persistence.
New entities also reserve their root ID. Direct Entity API saves use the same
path; caller-selected IDs and ordinary restore, delete and revision deletion
are refused. Presave policy and field validation remain with the owning entity.
The handler grants no business permission. Target-only helpers must not enable
a legacy writer after authority leaves its permitted states.

Reservations and field writes share the actual storage connection and parent
transaction. Late hook exceptions and errors roll back both; an outer command
can still roll back the complete operation. Command receipts own application
retry semantics. Storage generates a private operation key for each save,
not a public idempotency key. Qualified history replay is a distinct path and
must preserve exact identifiers without calling this ordinary allocator.

The installed synthetic proof covers both source and target Entity API writes,
retained histories, stale edits, explicit identity refusal, current authority,
outer rollback and late hook failure. Selecting this handler does not qualify a
real deployment's writer fence, protected history, or complete writer inventory.
