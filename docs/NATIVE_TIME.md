# Native private time

`agency_engagement.time` provides native engagement, assignment, entry, timer and
submission, draft-edit and issued-statement commands over Agency-owned revisioned entities. Enabling the module
installs empty stores. The default `TimeEnvironmentInterface` implementation
refuses every operation. Installation does not create identity, assignment,
permission, client membership, evidence delivery or source authority.

An installation supplies current active-account to Person and tenant resolution,
explicit operation permissions, current Person/capability and Organization
validation, and required minimized evidence on the same database connection.
Identity and organization links confer no permission. No payment engine is
called. The adapter must not commit, replace or escape the owned transaction.
Its `actor()` resolves and retains current authority/generation locks on the same
connection before the native writer mutex is acquired. Rechecks retain this lock
order through the owned root transaction.

## Command contract

- A coordinator creates internal work with no Organization, or work bound to an
  explicitly verified Organization. A contributor or reviewer receives an offer
  and accepts it as the intended current Person. Legacy active flags cannot be
  converted into accepted offers without a qualified source contract.
- An offer may list required credential kinds: published terms of the
  `agency_credential_kind` vocabulary. Acceptance evaluates the
  `participant_ready_for_assignment` criterion inside its transaction through
  the workforce readiness query, and refuses with `participant_not_ready` when
  any requirement is unmet. Readiness is computed at acceptance and never
  stored, so an offer made while the person was ready is refused if a
  credential has since expired, been rejected or had its evidence replaced.
  Without the workforce readiness query, acceptance is refused.
- The intended current Person may decline an offer at its inspected revision.
  `declined` is terminal and creates no time; the offer revision is retained.
- A coordinator changes commercial terms at the inspected engagement revision.
  The billable default applies to a new entry unless it supplies an explicit
  value. Timer completion uses the current engagement default. Only `open`
  permits new entries or timers. Existing draft corrections and timer completion
  keep their usual authorization when the commercial state changes.
- A coordinator may revoke an offered or accepted assignment at its inspected
  revision. Its open timers become retained stopped revisions with a revocation reason in the same transaction,
  without creating time. Current contributor/reviewer access stops immediately.
  `reofferAssignment` requires a coordinator, current Person validation and the
  inspected revoked revision. It retains assignment identity and history while
  returning to `offered`; only fresh explicit participant acceptance restores
  capability. Required-evidence failure rolls back that renewal.
- Recording, corrections, current/historical reads and bounded listings require
  the current contributor's accepted assignment and active engagement. Generic
  entity create, read, update, deletion and revision deletion grant no access.
- Duration input keeps exact integer seconds. Interval input keeps exact UTC
  start/end and display timezone. Corrections require the current draft revision;
  prior values, UUID and history remain retained.
- `copyEntry`, `splitEntry` and `moveEntry` require the inspected own draft
  revision. Copy confirms exact duration and timezone without inventing an
  interval. Split conserves exact seconds; moving interval time requires new
  explicit endpoints with unchanged duration. New draft creation also requires
  an engagement open to new time.
- Each transformation returns a revisioned edit receipt and ordered entry pins.
  `readEdit` returns retained before/after/undo pins and current undo eligibility.
  `undoEdit` requires the exact edit revision and all after pins, then creates
  compensating revisions and voids only newly created entries. Stale, submitted
  or foreign entries refuse; evidence failure rolls back the whole operation.
  Exact retries still require current identity and accepted assignment access.
- A person may have one open timer across assignments. `closeTimer` retains its
  existing immediate-entry behavior. `stopTimer` instead retains exact raw
  instants without creating time; `switchTimer` stops and opens at one server
  instant atomically. The explicit IANA timezone records presentation provenance.
  Nonpositive or overlong intervals remain visible as anomalies rather than
  being clamped; recovery refuses durations outside the accepted input bounds.
- `recoverTimerDraft` requires the current accepted contributor assignment and
  creates one draft plus its immutable entry-revision pin. Retried or already
  materialized sessions return that same pin. Revocation stops raw timing with
  reason `revoked`; it never restores recording authority. Explicit void remains
  a discard and cannot be recovered through this command. Re-offer/reactivation
  is not implicit.
- Submission pins exact current own draft revisions within a bounded half-open
  period. Interval entries must fit by their actual UTC start/end; duration-only
  entries use their display work date. Review requires separate explicit permission and an accepted reviewer
  assignment on that engagement. Self-review, stale pins and terminal changes
  refuse. Entries and the submission transition together. `reviewSubmissions`
  accepts up to 25 distinct inspected submissions and preflights every revision,
  assignment and entry pin before writing. A stale item, overlapping pin or
  evidence failure rolls back the entire batch.

Every command owns its root transaction and a durable shared writer lock. Retry
receipts are scoped to current account, operation and opaque key, with tenant
and Person binding in the fingerprint; changed input
refuses, and retry still checks current authority. Evidence failure or callback
mutation of current or retained historical rows rolls back records and receipts.
Pending command objects are detached from the shared entity cache.
Results expose IDs, UUIDs and revision IDs; required evidence adds only the
operation, entity type and accountable account ID. Private prose, seconds and
billing values are excluded. Local persistence is not signed delivery evidence.

Configured field policy remains additional to native operation/assignment
permissions. A complete private projection refuses when any required field is
not viewable; it does not return a partial body with ambiguous omissions.
Mutations check edit access on changed business fields, leaving unchanged private
fields alone. Field decisions are rechecked before final retained-row checks and
commit. Native system identity and revision bookkeeping are not caller-editable
fields. An exact retry remains a no-write identity receipt: it repeats current
actor, operation and assignment authorization, but does not require an edit grant
for fields it no longer changes. It never replays stored private projections.
Every returned identity and nested version pin still requires current field view
access, on initial execution and retry. An unreadable receipt rolls back a new
mutation and its evidence. Reading the resulting record separately requires
current field view access for that projection.
Authorized prose projections include `authored_hashes` calculated from
complete stored field values, so hosts need not guess historical source hashes.

The ontology declares every stored property marking. The generic entity access
handler denies all audiences; narrowly projected command reads enforce tenant
and assignment checks. Installations must qualify their identity and evidence
adapters before use, including independent signed-evidence delivery.

An installation requiring supplemental command context may implement
`TimeCommandCompletionInterface::complete(operation, key, receipt)`. The service
calls it for a successful mutation and an exact retry, inside the same owned
root transaction and before commit. Missing required context must throw there,
so native rows, host context, audit and receipt effects roll back together.
Current actor and command guards are rechecked afterward. This callback cannot
replace permissions, commit the transaction or introduce a legacy fallback.
Environments without this optional requirement retain their existing behavior.

## Supplemental authored prose

`withAuthoredSource(type, id, callback)` owns the native root transaction and
current source locks while the host reads or appends supplemental prose and
required audit. The closed policy uses coordinator permission for engagement
title, current own contributor access for entry note/public summary/task label,
and current reviewer access for submission return reason. Each field also needs
view and edit field access for the actual actor. The callback receives a scalar
current identity/revision plus allowed `value` and `source_hash` fields and the
same database connection. Hashes use SHA-256 over JSON of the complete Drupal
field value list, without normalization. The host checks expected UUID, revision,
hash and prose version inside the callback. Native entity writes, outer root
transactions, transaction replacement and external effects are forbidden.
Current actor, source authorization and field projection are rechecked before
commit; native source/history drift and host callback failures roll back.

## Civil-week review

`submitWeek(key, assignment, monday, entries)` selects current own draft revisions
by their recorded civil date through Sunday inclusive, independent of timezone
and daylight-saving changes. `period_basis=civil_week` and `week_start` make this
contract explicit; its UTC period labels are not interval membership bounds.
Existing `submitTime` retains its instant-period contract.

`returnSubmission` requires the inspected submitted revision, a current separate
reviewer and a nonempty private reason of at most 2,000 characters. It retains
the prior submitted member pins and creates draft entry revisions to release
correction authority; it does not rewrite old entry history. `resubmitWeek`
requires the inspected returned revision and current contributor authority,
retains the submission UUID, accepts replacement current draft membership in the
same week, and clears the current reason. Older reasons and member snapshots
remain readable under current authorization. Required evidence failure rolls
back every entry, submission and receipt. Existing terminal rejection remains
unchanged; it is not the civil return path.

Update 11007 gives historical submissions an explicit `instant` basis, leaving
civil dates and reasons unknown. It refuses conflicting storage and does not
infer civil-week semantics from historical timestamps.

## Bounded native reads

`listOwnAssignmentOffers(after, limit, capability)` uses participant permission
and bounded ID cursors to discover only current own offers in the same tenant.
It returns the assignment projection and a minimal engagement identity/title.
It grants no recording, review or broader engagement access.

`readEngagement` and `readAssignment` accept an optional retained revision and
an explicit `coordinate`, `contributor` or `reviewer` scope. Their list methods
use ID cursors and a limit of 1–50. Assigned engagement listings require a current
accepted capability. Own assignment reads may expose an offer to its intended
Person, but never grant recording or review permission. Coordinators can inspect
same-tenant assignments, including retained revoked versions.

`readSubmission(id, revision, review)` and
`listSubmissions(engagement, review, after, limit)` distinguish own contributor
history from assigned reviewer history. An explicit null review mode first
resolves the participating actor, selects owner or reviewer by the current
same-tenant owner binding, then requires the corresponding record or review
permission and assignment. It never retries a denied scope as another role. A historical request rechecks current
access and exact tenant, UUID, Person and assignment identity. Every retained
entry pin must contain exactly its ID, UUID and submitted revision, match that
assignment and Person, and resolve to retained history. Explicit submission reads also include the inspected immutable entry
projections for the authorized owner or reviewer; list pages retain pins only. The submission history reader combines the selected detail with the current revision
and an ordered page of revision IDs and states. Its cursor is the last revision
on the returned page. Contributor and reviewer screens must pass their own
explicit scope. Civil-week return reasons are private authored prose exposed only in these
currently authorized own/reviewer projections.

`readOwnTimer()` selects the current open timer; supplying its ID reads retained
closed, stopped or void state for the current owner. An explicit ID and revision
select immutable history under the current owner checks, so host retry context
can use the originally inspected state. `listOwnTimers` is bounded
and ordered by ID. Raw owner-only timer reads and stopping do not require a
still-accepted assignment, so assignment loss cannot hide elapsed evidence.
They expose only explicitly resolved engagement and optional entry IDs for
routing, never linked bodies or materialization authority. IDs come from
same-tenant UUID bindings and retained entry pins; missing historical pins are
not guessed.
Entry reads expose declared date, timezone, interval, status and private context
fields only to the currently authorized owner. Host adapters own presentation,
label resolution and external tracker transport.

Every read owns its root transaction. Dispatchers may use a routing hint, but
must not wrap native commands in an outer transaction or fall back to legacy
storage after a native authority refusal. The configured environment locks and
rechecks actual authority inside the native-owned transaction.

## Installation and retention

Update 11002 preflights the five initial native record types and command tables
before creating any of them. Update 11003 separately preflights and installs
empty statement storage. A
collision or partial update refuses for reviewed recovery; it never adopts a
same-named table as proof of ownership. Update 11001 remains scoped to client
journals. Update 11004 adds commercial terms and keeps existing and historical
engagements internal, open and non-billable by default. Update 11005 separately
preflights and installs empty revisioned draft edit storage. Update 11006 adds
UTC provenance to existing native timers and nullable stop/entry-pin metadata.
It does not guess missing historical entry revisions or reinterpret old voided
sessions; legacy timer migration must supply reviewed lineage. Recovering an old
closed session without a retained pin refuses pending that qualification.
Populated base/revision
tables and command receipts block routine
uninstall, as does unverifiable recovery storage. The singleton lock row is not
business data and does not prevent removing an otherwise empty module.

These native types are not qualified source copies. Existing host identifiers,
translated/configured fields, client anchors, tracker references, immutable
statement bytes, evidence history and authority registers require their accepted
source-specific mappings and inverse proofs. No copier, source rewrite, public
route, statement/PDF renderer, settlement adapter or host cutover is introduced.
The older synthetic read/review ports keep their refusal contract; applications
use the explicit native service only after configuring its environment.

## Reviewed amendments

`proposeAmendment` requires a current own accepted entry at its inspected
revision, normalized replacement values and a bounded private reason. One
pending proposal per entry is allowed. Proposal creation leaves the accepted
entry unchanged. `reviewAmendment` requires a separate currently assigned
reviewer and the exact pending and source revisions. Approval appends a new
accepted entry revision; returning retains the proposal and a required reason
without changing the entry. Prior submission membership and issued document
snapshots remain immutable. The native accepted entry head advances separately.
`listPendingAmendments(engagement, after, limit)` discovers only pending non-self
proposal identities under current reviewer authority. It filters before bounded
pagination and applies current field policy; proposal details still require an
independent authorized read.
`readAmendment` selects current owner or reviewer authority before projecting the
retained source and proposal. Stored proposals are revalidated against the
closed input schema before application; identity or state injection refuses.
All records, receipts and required evidence share one owned root transaction.

Update 11008 installs empty revisioned amendment storage only after both names
are clear. It does not reconstruct legacy proposal history or approval heads.
Populated or unverifiable amendment storage blocks routine uninstall; source
mapping and inverse proof remain separate release prerequisites.

`TimeAmendmentInverse` reconstructs the closed native amendment shape and
revalidates stored proposal bytes through `TimeInput` without host tracker
keys. Hosts restore tracker context outside Agency and must still prove the
full source inverse. Pending imported proposals may keep their original
`retained_source` pin after cutover materialization advances the accepted
entry head; `readAmendment` still requires the admitted retained-history pair
and refuses a non-accepted materialization head or a non-accepted
`entry_revision`. `TimeCommandInverse` proves retained `agency_time_command`
digests and replayable identity receipts for exact retries and inverse
qualification without storing private command bodies.

## Issued statements

`issueStatement` pins up to 100 inspected accepted entry revisions, public prose,
exact seconds and optional budget in one immutable issued snapshot. Every entry
must belong to work with the same currently verified Organization. Internal work
without an Organization cannot be issued as a client statement. A separate
`publish` environment permission and accepted reviewer assignment for every work
container are required; self-publication refuses. Weekly submission identity is
not the statement identity. Statements never contain private notes, monetary
amounts, currency or a paid/settled transition.

`readStatement` is the private publisher/reviewer door. It returns the frozen
public body only after current tenant, Organization and every reviewer assignment
are checked. It is not a client route or a bearer reader. The older synthetic
statement port stays unavailable. Client identity/Profile anchors, source row
IDs, historical bytes, challenges and client-facing read policies remain part
of the separately qualified source contract; native issuance is not a copier.

Generic save/delete/revision restoration refuses. Populated statements block
routine uninstall. Retry and evidence use the same root transaction, current
identity fingerprint and retained-history checks as the private time commands.

Imported assignments may carry `retained_active` authority with consent explicitly
unknown. Ordinary commands cannot create this state. A configured
`TimeRetainedAuthorityInterface` must prove the exact imported assignment, work,
capability, historical identity and generation-bound immutable crosswalk on the
same connection. A stored digest alone grants nothing. Missing, malformed or
stale custody refuses access; required custody is checked again before commit.
The retained grant preserves only the original capability scope. Explicit
participant acceptance appends an accepted revision; revocation withdraws the
grant, and a later reoffer still requires fresh acceptance. Update 11009 adds
nullable provenance without inferring consent or changing historical grants.

Imported original entry revisions use `retained_source` rather than fabricated
submission or approval events. Current writable states require separately
labeled cutover materialization. Historical submission members and amendment
sources require `TimeRetainedHistoryInterface` proofs of their exact original
source relationship and both revision crosswalks, on the same locked generation.
Missing proof refuses the complete read. This does not relax current submission,
review or amendment mutation states. The host verifier must retain original
revision custody across an authorized later acceptance or revocation revision;
current identity, capability and authority generation must still match.

`listApprovedPublicEntries(engagement, after, limit, scope)` supplies bounded
current approved document inputs for explicit `publish` or `invoice` permission,
always under a current reviewer assignment and excluding the actor's own work.
It returns native identity, Person UUID, recorded date, seconds, billable flag,
task label and public summary, plus hashes for only those two public prose fields.
It never returns private notes or tracker metadata. Work reads accept the same
commercial scopes. This page is not an unbilled filter: durable invoice membership
and supersession must be checked separately when the draft is created.

An installation may implement `TimeDocumentPresentationInterface::captureDocument`
to freeze presentation alongside a new native statement or invoice draft. The callback receives
the actor, document kind and receipt, immutable snapshot, and authorized public
source descriptors with actual language and exact field hashes. It uses the same
connection and owned root; it may not change native prices, body or source rows,
commit or replace the transaction, or perform external effects. An unavailable
required adapter throws. A host requiring presentation must also use command
completion to verify matching retained presentation on both new commands and
retries. Exact retries never recapture labels, prose or recipient preferences.
Each entry descriptor carries its verified `engagement_uuid`. Group descriptors
by that UUID, preserving their order within each engagement, to align them with
statement lines when the submitted revisions interleave different engagements.
A host can use `withDocumentWorkspace()` to read the work selector, selected
engagement, eligible revisions and document list within one native transaction.
Statement and invoice views require their respective permissions and reviewer
assignment. Amendment review requires its reviewer scope. Management requires
coordination authority. A revision preview requires the current complete claim.
The projection callback runs before the final authorization and integrity checks.

The invoice workspace can request up to 100 approved, unclaimed billable entries
with `withUnbilledInvoicePage()`. Its callback receives the inspected engagement
revision, a page of public lines and a flag for another eligible line. The
selection and host label resolution share the authorized read transaction.
Staff reads of statements and invoices accept an optional presentation callback.
It receives the authorized projection inside the provider transaction and must
return an array. Use it for retained local presentation. Actor, record and
field access are checked before returning. Callbacks must have no external effects.
Source language may be `und`; it is never replaced by recipient locale.


## Invoice drafts and document navigation

`draftInvoice` requires invoice permission, current assigned non-self reviewer
access, an inspected hourly engagement, exact approved entry revisions and
validated currency/rate terms. The immutable draft retains its engagement
revision and every entry pin. Exclusive entry claims prevent concurrent or
repeated billing under a new key. A superseding draft must retain the complete
old membership and current ownership of every claim; prior bodies stay unchanged.
Rounding remains nearest minor unit, half up per line, from exact seconds.
There is no paid state or payment command.

`listUnbilledApprovedEntries` filters claims before bounded pagination.
`previewInvoiceRevision` refuses superseded claims and returns currently approved
public source lines. `readInvoice` retains the frozen body under current reviewer
and organization authority; `listInvoices` returns bounded newest-first identities.
Invoice and statement reads expose their guarded saved creation timestamp.
Native statement and invoice IDs belong to distinct entity namespaces. Hosts
must use explicit type/UUID mappings for routes and any shared legacy document
namespace, never assume numeric identity across stores.

`listStatements` uses an exact engagement membership index before pagination.
Every grouped engagement must still authorize, even when only one was selected.
Index and snapshot disagreement refuses the read, and required callbacks cannot
replace inspected or newly written membership. Update 11010 creates empty
invoice and claim stores, refusing pre-existing stores without qualified custody.
Update 11011 indexes only validated existing native statements without rewriting
snapshots; neither update imports legacy documents. Source migration and inverse
qualification remain separate prerequisites.

The civil-week workspace pages assigned engagements, a contributor’s own entries,
and weekly submissions independently. Reviewers see other contributors’ submitted
work for their assigned engagements. Interval overlap uses strict UTC endpoints
across the contributor’s active assignments. The week filter uses recorded dates.

The personal workspace lists current contributor assignments with favorites and
recent timer activity. Each engagement's entries and draft edits have independent
cursors. Filtering entries by recorded date preserves the contributor's totals
across all dates. Stopped timers remain visible to their owner after assignment
withdrawal, with recovery availability reflecting current assignment authority.

## Contributor pages

Use `TimeEntryReads::page()` to select current entries for one contributor
and engagement. Map `entry_date` to a base column containing ISO calendar
dates. Pass both inclusive dates for a one to seven day window, or omit
both for an unfiltered page. Filter dates before applying the limit.

Request 1 to 100 rows. When `more` is true, pass the last returned entry
ID as the next cursor with the same engagement and dates. The extra row
is never projected. Assignment and row checks run inside the read boundary.
An invalid period or a changed record fails the page. Existing callers of
`listing()` continue to receive only the entry array.
