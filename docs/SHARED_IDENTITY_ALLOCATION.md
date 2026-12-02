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
