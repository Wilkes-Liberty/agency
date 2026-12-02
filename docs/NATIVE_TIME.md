# Native private time

`agency_engagement.time` provides native engagement, assignment, entry, timer and
submission commands over Agency-owned revisioned entities. Enabling the module
installs empty stores. The default `TimeEnvironmentInterface` implementation
refuses every operation. Installation does not create identity, assignment,
permission, client membership, evidence delivery or source authority.

An installation supplies current active-account to Person and tenant resolution,
explicit operation permissions, current Person/capability and Organization
validation, and required minimized evidence on the same database connection.
Identity and organization links confer no permission. No payment engine is
called. The adapter must not commit, replace or escape the owned transaction.

## Command contract

- A coordinator creates internal work with no Organization, or work bound to an
  explicitly verified Organization. A contributor or reviewer receives an offer
  and accepts it as the intended current Person. Legacy active flags cannot be
  converted into accepted offers without a qualified source contract.
- A coordinator may revoke an offered or accepted assignment at its inspected
  revision. Its open timers become retained void revisions in the same transaction,
  without creating time. Current contributor/reviewer access stops immediately.
  Re-offering or reactivating withdrawn assignments is not implicit.
- Recording, corrections, current/historical reads and bounded listings require
  the current contributor's accepted assignment and active engagement. Generic
  entity create, read, update, deletion and revision deletion grant no access.
- Duration input keeps exact integer seconds. Interval input keeps exact UTC
  start/end and display timezone. Corrections require the current draft revision;
  prior values, UUID and history remain retained.
- A person may have one open timer across assignments. Closing records its exact
  elapsed seconds and entry in the same transaction. Voiding retains the timer.
- Submission pins exact current own draft revisions within a bounded half-open
  period. Interval entries must fit by their actual UTC start/end; duration-only
  entries use their display work date. Review requires separate explicit permission and an accepted reviewer
  assignment on that engagement. Self-review, stale pins and terminal changes
  refuse. Entries and the submission transition together. `reviewSubmissions`
  accepts up to 25 distinct inspected submissions and preflights every revision,
  assignment and entry pin before writing. A stale item, overlapping pin or
  evidence failure rolls back the entire batch. Statement issuance remains
  outside this service.

Every command owns its root transaction and a durable shared writer lock. Retry
receipts are scoped to current account, operation and opaque key, with tenant
and Person binding in the fingerprint; changed input
refuses, and retry still checks current authority. Evidence failure or callback
mutation of current or retained historical rows rolls back records and receipts.
Pending command objects are detached from the shared entity cache.
Results expose IDs, UUIDs and revision IDs; required evidence adds only the
operation, entity type and accountable account ID. Private prose, seconds and
billing values are excluded. Local persistence is not signed delivery evidence.

The ontology declares every stored property marking. The generic entity access
handler denies all audiences; narrowly projected command reads enforce tenant
and assignment checks. Installations must qualify their identity and evidence
adapters before use, including independent signed-evidence delivery.

## Installation and retention

Update 11002 preflights every native table name before creating any of them. A
collision or partial update refuses for reviewed recovery; it never adopts a
same-named table as proof of ownership. Update 11001 remains scoped to client
journals. Populated base/revision tables and command receipts block routine
uninstall, as does unverifiable recovery storage. The singleton lock row is not
business data and does not prevent removing an otherwise empty module.

These native types are not qualified source copies. Existing host identifiers,
translated/configured fields, client anchors, tracker references, immutable
statement bytes, evidence history and authority registers require their accepted
source-specific mappings and inverse proofs. No copier, source rewrite, public
route, statement/PDF renderer, settlement adapter or host cutover is introduced.
The older synthetic read/review ports keep their refusal contract; applications
use the explicit native service only after configuring its environment.
