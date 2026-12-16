# Time transfer (Slice 4)

Status: **accepted Slice 4 design; implementation and migration qualification
remain incomplete**. The accepted source contract preserves exact integer
seconds and revisionable time sessions. Internal engagements may lack a client
organization. Existing assignment flags do not establish participant consent
or an offered/accepted history. Statement snapshots preserve their actual source
identity and frozen content; they do not imply invoice or payment settlement.

Five native time record types are registered for explicit new-record commands;
[the native contract](NATIVE_TIME.md) defines their authority and evidence boundary.
Source transfer and its security/qualification checks remain incomplete. Design acceptance does not authorize shadow writes,
real-data migration, a production authority change or host removal. The
remaining proposed details below must not override these accepted source
constraints. Host source and runtime consumers require current qualification
for each installation.

See the [ontology](ONTOLOGY.md) and [migration contract](MIGRATION.md).
Authority remains `legacy`; later states are `shadow`, `agency` and `removed`.
ID-preserving transfer requires separate tenant-neutral Agency types and a
qualified lineage map. No source copier or automatic authority handover is registered.

No tenant name, policy period, operating record or credential belongs in
this package. Host identity, File Gate, Field Guard and Audit Chain remain
independent dependencies. Payment-engine ownership is unchanged. Enabling
`agency_staff` still creates no engagement, assignment, time record,
statement, client membership or feed, and sends no message.

## 1. Responsibilities in scope

Inventory engagement, assignment, time, statements, membership and commercial
projections with their callers and tests. Row ids S4-L1–L8 are design labels,
not ontology machine names or evidence of runtime authority.

| Proposed row | Current authority (ledger) | Target | Notes |
| --- | --- | --- | --- |
| S4-L1 Engagement | Host `chronicle_time` content entity `wl_time_engagement` | Agency engagement (`agency_engagement`, proposed `agency_engagement` submodule) | Agreed work container. Links to a client organization (Slice 3). Not a Discovery relationship and not a CRM opportunity. |
| S4-L2 Assignment | Host `chronicle_time` content entity `wl_time_assignment` | Agency assignment (`agency_assignment`) | Per-engagement assignment decides who may record versus review. Observed host rule: an administrator flag does not shortcut those checks. Assignment is not roster membership and not an access grant. |
| S4-L3 Time entry | Host `chronicle_time` content entity `wl_time_entry` | Agency time entry (`agency_time_entry`) | Exact integer seconds and billable flags are financial. An entry belongs to one assignment. |
| S4-L4 Time session | Host `chronicle_time` content entity `wl_time_session` | Agency time session (`agency_time_session`) | Revisionable open/closed/void timer. Preserve every source revision and enforce one open timer per contributor. |
| S4-L5 Time submission | Host `chronicle_time` content entity `wl_time_submission` | Agency time submission (`agency_time_submission`) | Bundles entries for review. Approval history is preserved exactly. Acceptance is not settlement. |
| S4-L6 Statement snapshots and invoice drafts | Host `chronicle_time` (pinned/approved snapshots) plus merchant invoice drafts | Agency statement (`agency_statement`) for snapshots; merchant invoice lifecycle belongs to Agency; current host drafts remain authoritative until verified transfer | Ontology `agency_statement` has no `legacy_sources` yet. Statements remain distinct from invoices; payment execution remains independent. |
| S4-L7 Client membership and eligibility policy | Host `chronicle_client_auth` | Agency policy; authentication and tenant identity wiring stay shared | Depends on Slice 3 client organizations and on engagement/assignment access. Placement was reviewed in the Slice 2 threat model and left open in [Workforce transfer](WORKFORCE_TRANSFER.md) §10.5. Distinct from Slice 2 roster `agency_membership`. |
| S4-L8 Business feeds and commercial-account projections | Host `chronicle_api` (business part) | Agency projections; host keeps transport | These feeds read across staff, CRM and engagement records, so they move after their sources. `ClientProfileProjection` composes the ratified clientProfile allowlist (not personProfile). Payment-read / collection decisions use storage-free `PaymentReadPolicy` / `PaymentCollectionPolicy`; Moneta execution stays separate. See [API membership recruiting gap](API_MEMBERSHIP_RECRUITING_GAP.md). |

Out of Slice 4: Discovery relationships (already Agency), Slice 2
workforce/personnel, Slice 3 CRM and intake, expenses, credentials,
roster availability, marketing, contracts/agreements (Slice 5), the
disabled `wl_*` twin modules, and the payment
engine (orders, payment intents, provider settlement).

Observed: `agency_staff` already owns invitation-only Discovery.
Discovery commands do not create an engagement, assignment, time record
or statement. Slice 4 must preserve that wall and the converse: time
commands do not create Discovery, workforce or CRM authority.

## 2. Target object types and actions

Engagement, Assignment, TimeEntry, TimeSession and TimeSubmission have native
providers. Statement remains proposed. Machine names and property markings
are in `ontology/ontology.yml`. Source transfer must preserve the accepted
source contracts independently of native provider installation.
Existing Discovery storage names are observed and must not be reused as
engagement or time paths. Native creation is not a source-history migration.

| Proposed object | Observed related storage | Slice 4 role |
| --- | --- | --- |
| Engagement (`agency_engagement`) | Host `wl_time_engagement` | Agreed work container. Internal engagements may have no client organization; client bindings require review. Lifecycle proposed: `agreed`, `active`, `completed`, `cancelled`. |
| Assignment (`agency_assignment`) | Host `wl_time_assignment` | Offer/accept against one engagement and one person. Not roster membership. Not an access grant. Lifecycle proposed: `offered`, `accepted`, `declined`, `completed`. |
| Time entry (`agency_time_entry`) | Host `wl_time_entry` | Exact integer seconds and billable flag; never round source duration to minutes. Lifecycle proposed: `drafted`, `submitted`, `accepted`, `rejected`. |
| Time session (`agency_time_session`) | Host `wl_time_session` | Revisionable timer with one open session per contributor, including across assignments. Lifecycle proposed: `open`, `closed`, `void`. |
| Time submission (`agency_time_submission`) | Host `wl_time_submission` | Review bundle for a period. Approval of a submission is not settlement. Lifecycle proposed: `submitted`, `accepted`, `rejected`. |
| Draft edit (`agency_time_edit`) | Host `wl_time_edit` journal | Preserve edit identity, operation, before/after revision pins and compensating undo pins through an explicit reviewed crosswalk. The native revisioned provider does not itself qualify journal import or reversal. |
| Statement (`agency_statement`) | Host statement-kind rows in `wl_time_document` (serial ID, no source UUID or VID) | Frozen approved-entry revision snapshots. Import as issued with exact body/source bytes and verified client anchors. Do not infer monetary amount, currency or settlement from a statement. |
| Client membership (name open, §10.3) | Host `chronicle_client_auth` membership/eligibility (stores **unverified**) | Eligibility to see or act on a client organization. Not Slice 2 roster `agency_membership` (legacy source `chronicle_personnel`). Not a Drupal role grant. |
| Commercial feed projections | Host `chronicle_api` business feeds | Allowlisted reads. No durable Agency entity. Host keeps HTTP transport. |

Proposed actions (ontology placeholders; no service yet):

| Action | Actor | Effect |
| --- | --- | --- |
| `offerAssignment` | Eligible coordinator (`agency_engagement.coordinate`) | Creates an assignment in `offered`. Creates no access grant, uid, role or Discovery entitlement. |
| `acceptAssignment` | Entitled principal | Moves `offered` → `accepted`. Acceptance is not settlement and not a roster write. |
| `submitTime` | Entitled principal | Submits the actor's own entries for a period. Entries in the submission must belong to the actor. |
| `acceptTimeSubmission` | Eligible coordinator | Accepts or rejects a submission. Optional host reviewer-approval policy. Does not move money. |
| `issueStatement` | Eligible coordinator | Freezes approved entry revisions and their exact presentation. Does not infer submission joins or payment facts. |

Proposed reads (host transport, Agency projection):

- Contributor time workspace for assignments the principal may record.
- Reviewer workspace for assignments the principal may review.
- Coordinator read of one engagement and its assignments.
- Statement snapshot read for an entitled reviewer or coordinator.
- Commercial-account feed projections after their source domains are
  Agency-authoritative.

Lifecycle walls this slice must keep:

- Assignment accepted ≠ roster membership ≠ access grant.
- Time submission accepted ≠ statement issued ≠ payment initiated.
- Client membership ≠ employee/contractor classification ≠ Discovery
  participation.

## 3. Separation rule

Engagement/time records, workforce entitlements, Discovery entitlements
and payment-engine records never share a code path and never grant each
other's privileges.

Observed Discovery wall (`docs/DISCOVERY_CONTRACT.md`): no Discovery
command creates employment classification, roster membership or
assignment; CRM, staff, client, partner, pending and machine credentials
do not acquire Discovery authority through role names.

Slice 4 adds the converse and the settlement wall:

- Engagement, assignment, time and statement writes live under a later
  `Drupal\agency_engagement\` (or the operator-approved submodule name
  from [Ontology](ONTOLOGY.md) question 3). They must not call
  `RelationshipCommands`, `InvitationCommands`, `RelationshipReads`,
  workforce interfaces, or write `agency_discovery` /
  `agency_invitation` / `agency_entitlement`.
- Discovery and workforce commands must not call engagement interfaces
  or write `agency_engagement` / `agency_assignment` / `agency_time_*` /
  `agency_statement`.
- An assignment never authorizes a Discovery workspace, summary or
  queue row, and never writes Slice 2 roster membership.
- A Discovery or workforce entitlement never authorizes time record,
  review, statement issue or client-membership grant.
- Client membership never mints a broad employee or client Drupal role.
  Subject-binding and deny semantics stay exact.
- An issued statement is not evidence of monetary settlement or a dispute.
  Payment engines remain authoritative for payment execution and confirmation;
  statement transfer must not synthesize those states.
- Shared Person or Organization rows, when introduced by earlier
  slices, are links only. Authorization is recomputed from the
  assignment-scoped or membership-scoped entitlement on every read.

The existing Discovery mutex and outbox remain Discovery's. Workforce
expand (Slice 2) needs its own transaction boundary. Engagement expand
needs a third. A time write cannot take the Discovery or workforce
fence. That storage work is expand, not this document.

## 4. Client membership and eligibility

The host `chronicle_client_auth` module stays enabled as the
authentication and tenant-identity adapter. Slice 4 proposes to move
**membership and eligibility policy** only.

This is not the dormant `chronicle_client_access` invitation protocol
(Slice 2 adapts that protocol into Agency Staff and must not enable the
dormant module). It is not Slice 2 roster `agency_membership`.

Rules:

- Tenant identity is derived by the host, never from a caller-supplied
  type argument. Cross-tenant denial is a slice gate.
- Eligibility is recomputed on every read from the Agency policy plus
  the current membership row. A cached feed or session flag is not
  authority.
- Granting or ending client membership does not create a user, role,
  Profile, engagement, assignment or Discovery relationship.
- A client-membership grant is not permission to record time. Recording
  still requires an accepted assignment on that engagement.
- A client-membership grant is not permission to read personnel,
  Discovery or financial records outside the allowlisted projection.
- Field Guard remains on coordinator grant/end paths. Person references
  are `personal`; eligibility flags are `internal` until a field map
  exists.

Observed host constraint to preserve (host ledger
slice-specific acceptance; host PHP **unverified** from this checkout):
no broad employee or client role is granted by the membership move.
Tests must prove the existing subject-binding and deny semantics.

## 5. Business feeds and commercial projections

Ledger S4 split: Agency owns the projection. The host keeps HTTP
transport, authentication session plumbing, CSRF, cache headers and
translation.

These feeds read staff, CRM and engagement records. They therefore
cut over only after the source domains they project have left `legacy`.
A feed adapter may exist in shadow while sources are still host-owned;
it must not become the authority for any source record.

Rules:

- A feed is an audience-specific projection, not permission to read
  underlying personnel, client or financial records.
- Each projected property carries a marking. The projection allowlist
  is the intersection of audience, marking, entitlement and Field Guard
  where the host still enforces field permission.
- Host transport must use private no-store caching, matching Discovery
  reads.
- Identity is resolved before protected identifier lookup so missing
  and existing identifiers stay observably identical.
- Discovery, workforce invitation and payment-engine facts are not
  smuggled into a commercial-account feed.

Allowlisted audiences proposed for Slice 4 feeds remain an operator
decision (§10.5). Until that list is approved, expand ships no feed
route.

## 6. Data transfer

Lineage, copy and reconciliation tooling belong to `agency_migrate`
(package 05). Slice 4 specifies what that tool must preserve. Copier
plugins are host-supplied or a later capability-module concern; this
package does not ship them here.

| Legacy store (plan) | Proposed Agency type | Proposed copier plugin id | Preservation | Marking default until field map exists |
| --- | --- | --- | --- | --- |
| `wl_time_engagement` | `agency_engagement` | `time_engagement` | Integer id, UUID, revision ids, timestamps, revision authorship, actual client binding (including valid absence for internal work), status, title | `internal`; unmapped field fails the batch |
| `wl_time_assignment` | `agency_assignment` | `time_assignment` | Same identity fields; engagement and person references; record-versus-review capability | `internal` |
| `wl_time_entry` | `agency_time_entry` | `time_entry` | Same identity fields; assignment reference; exact integer seconds; billable; status | `financial` for seconds and billable |
| `wl_time_session` | `agency_time_session` | `time_session` | Integer id, UUID, every revision id, revision author/time metadata, contributor and assignment references, started/ended, status | `internal` |
| `wl_time_submission` | `agency_time_submission` | `time_submission` | Same identity fields; period bounds; status; **approval history exactly** | `internal`; reviewer notes `confidential` if present |
| `wl_time_document`, statement-kind rows only | `agency_statement` | `time_statement` | Original serial id, actor/time, exact body and source-list bytes, ordered entry IDs/VIDs, engagement membership set, verified client user/Profile anchors and immutable challenge receipts | Frozen source quantities `financial`, raw snapshots `confidential`, subject anchors `personal`; every property/history needs qualification |
| Merchant invoice drafts | none in this package | none | Agency domain; retained host authority pending verified transfer | `financial` if a later slice copies them |
| Client membership / eligibility rows | Client-membership object or policy store (§10.3) | `client_membership` only if durable rows exist | id/UUID/revision if the host store is an entity; subject binding; organization; eligibility | `personal` for person; `internal` for eligibility |
| Business feed consumers | Host transport over Agency projection | none | Response contracts unchanged | Per property |

Rules:

- Agency defines `agency_*` types. Migration copies rows with the same
  numeric id, UUID, revision ids (when the type is revisionable),
  timestamps and revision authorship, and writes a lineage map. Moving
  a host-named entity provider (`wl_time_*`) into this package is
  rejected (ID-preserving transfer; Option B was declined).
- Historical Audit Chain events that name a legacy type stay untouched.
  One minimized lineage event per migrated batch links legacy references
  to Agency references; the verifier may resolve either.
- Markings travel with data. An unmapped property stops migration.
- Private files stay under File Gate. File bytes are not copied.
- Synthetic fixtures only. No live engagements, time rows, statements
  or credentials in this repository.

Statement source rows have no UUID or revision ID. Target identifiers are
allocated once in the same transaction as lineage keyed by source namespace,
kind and serial id; they must never be reported as source identifiers. Reserve
the shared serial namespace against invoice-kind occupancy. Preserve each
`wl_time_challenge` receipt's id, actor, retry key, digest, reason and time.
The inverse rebuilds exact source/body bytes and membership rows; it never
issues, sends, deletes or reclassifies an invoice. Historical/deleted entry
references require a reviewed retention policy. Each client projection,
reviewer read and direct read/challenge door keeps its existing authorization
policy; do not silently apply one door's stricter predicates to another.
The remaining proposed statement ontology fields are not permission to infer
monetary values or settled/disputed history from these source snapshots.

Record the exact table, field, route, service and test inventory in the host
migration record. Verify current source and runtime consumers before expansion;
this package does not certify a host installation.

### 6.1 ID-preserving transfer conditions per type

ID-preserving transfer requires five conditions on
every copied type. They apply to Slice 4 as follows. Expand must fail
closed on any type that cannot meet all five.

#### Collision-free preflight

Before the first write, each copier checks destination integer ids,
UUIDs and (when revisionable) revision ids. A collision with a
different UUID fails the run; the copier does not renumber.

| Source | Extra preflight |
| --- | --- |
| `wl_time_engagement` | Destination `agency_engagement` id/UUID/revision free or already the same lineage pair. |
| `wl_time_assignment` | Same, plus the referenced engagement and person ids already have lineage or are in the same run's planned set. |
| `wl_time_entry` | Same, plus the referenced assignment is planned or already copied. |
| `wl_time_session` | Same on id/UUID and every revision id. Overlapping open sessions for one contributor, including across assignments, fail closed rather than merge. |
| `wl_time_submission` | Same, plus every bundled entry id is planned or already copied. |
| Statement snapshots | Preserve the source serial id; reserve its namespace shared with invoice-kind rows. Allocate target-only UUID/first VID once with table lineage. Verify exact frozen body/source bytes, ordered entry IDs/VIDs, integer-second quantities and client anchors; never reconstruct from current heads or require submission joins. |
| Client membership | Same if the host store is an entity. Duplicate subject+organization active rows fail closed. |

#### Reference retargeting

Preserving numbers alone does not preserve references. Each copier
must retarget entity-type names, routes and serialized references from
`wl_time_*` / host membership types to `agency_*` names.

| Source | References that must move |
| --- | --- |
| `wl_time_engagement` | Reviewed client organization binding when present; retain valid absent binding for internal engagements; routes that embed the engagement id; serialized entity-type strings in queues, state and config. |
| `wl_time_assignment` | Engagement and person references; record/review capability fields; routes and deep links that start a timer from an engagement. |
| `wl_time_entry` | Assignment reference; submission join rows; any serialized field that names `wl_time_entry`. |
| `wl_time_session` | Contributor and assignment references in every revision; tracker attribution tokens (opaque; do not decode into identity). |
| `wl_time_submission` | N:M entry join; reviewer/actor hashes; approval-history rows that name the legacy type. |
| Statement snapshots | Ordered historical entry IDs/VIDs, engagement membership set, verified client user/Profile anchors and challenge receipt document/actor references. Preserve original raw source/body bytes alongside any validated typed projection. |
| Client membership | Person/subject and organization references; eligibility policy keys; authmap remains host-owned and is not retargeted to an Agency user. |
| Feeds | Projection property paths; not a row copy. Host routes stay; payload type names change when sources are Agency-authoritative. |

A leftover serialized `wl_time_*` class name in a queue, state or
config item is a drain blocker (G7), not something the copier silently
rewrites outside the lineage map.

#### History and access reconciliation

Reconciliation verifies revisions, references, approval snapshots and
access-decision parity. Historical Audit Chain evidence is never
rewritten.

| Source | Reconciliation extras |
| --- | --- |
| `wl_time_engagement` | Count parity; status digest; reviewed client-binding integrity and valid absent internal bindings. |
| `wl_time_assignment` | Count parity; engagement and person integrity; record-versus-review access-decision parity for the same principal token. |
| `wl_time_entry` | Count parity; seconds/billable financial digest; assignment integrity. |
| `wl_time_session` | Count and revision-history parity; open/closed/void digest; no two open sessions for the same contributor after copy, including across assignments. |
| `wl_time_submission` | Count parity; **approval-history exactness**; period bounds; entry-join integrity. |
| Statement snapshots | Exact body/source-byte digests, ordered historical entry ID/VID list, engagement membership set, original actor/time, verified client anchors and exact integer-second quantities/formulas. Challenge receipts and each existing read/challenge door retain their source meaning. No inferred money or submission joins. |
| Client membership | Count parity; subject-binding parity; deny-semantics parity (missing and existing identifiers stay identical). |
| Feeds | Frozen host fixture parity after sources cut over; not a row digest. |

#### Resumable, idempotent copying

Retries must not duplicate records or overwrite divergent data. Observed
`agency_migrate` behavior: each record shares a transaction with its
lineage row; resume continues from the last committed source id; a
second complete run is a no-op; an occupied id with a different UUID is
refused.

Slice 4 adds: an interrupted submission copy must not leave a
submission without its entry-join rows. Session copy must not close or
void a source session. Approval-history rows copy in the same
transaction as the submission.

#### Authority cutover and rollback

One authoritative writer per domain. Host adapters read the
`agency_migrate` register. Shadow Agency rows are never used for
authorization. Rollback is replay through the lineage map, not a
database restore. Rehearse on a staging clone before any production
cutover. Production cutover is not authorized by this document.

Whether engagement/time, client membership and feeds share one register
row is §10.2.

## 7. Authority, shadow-write, reconciliation and rollback

Authority states match the `agency_migrate` register. English labels
such as "legacy-authoritative" stay in prose:

| State | Agency writes | Agency reads | Legacy writes | Legacy reads |
| --- | --- | --- | --- | --- |
| `legacy` | no | no | yes | yes |
| `shadow` | yes, parallel, never used for authorization | no | yes | yes |
| `agency` | yes | yes | no (fail closed and alert) | read-only overlap |
| `removed` | yes | yes | no | no; lineage remains for audit verification |

The host adapter reads this flag. This package ships no default and no
configuration schema for a Slice 4 domain in this change. The operator
still approves each transition as a Decision log line.

Shadow-write points for Slice 4 (after the legacy row commits, or in
the same host unit of work with a recorded uncertain recovery if one
side fails):

1. Engagement create/update after the legacy `wl_time_engagement` write.
2. `offerAssignment` / `acceptAssignment` after the legacy assignment
   write.
3. Time-session open/close/void after the legacy session write.
4. Time-entry draft/update after the legacy entry write.
5. `submitTime` after the legacy submission and entry-status write.
6. `acceptTimeSubmission` after the legacy approval-history write.
7. `issueStatement` after the statement-kind `wl_time_document` snapshot write.
8. Client-membership grant/end after the legacy membership write.

Feeds are reads. They do not shadow-write source records.

Reconciliation checks specific to Slice 4 (clean report required before
cutover):

- Count parity: engagements, assignments, entries, sessions,
  submissions, statement snapshots, membership rows, File Gate
  references if any.
- Per-field digests for actual financial source properties: exact seconds,
  billable and statement used/included/remaining seconds. Do not invent
  monetary totals or currency.
- Reference integrity: engagement → reviewed client organization when applicable
  (valid internal absence preserved); assignment → engagement + person;
  entry/session → contributor + assignment; submission ↔ entries; statement →
  historical entry revisions + engagement membership + verified client anchors;
  membership → person + organization.
- Access-decision parity: a principal entitled only to record cannot
  review; a reviewer cannot record on an assignment they do not hold;
  an administrator flag does not shortcut assignment checks; a
  Discovery participant cannot read time; a client member cannot read
  another organization's engagements; own-entry submits refuse foreign
  entries.
- Approval-history and statement-snapshot exactness.
- Token/session ceremony: voiding a session does not delete history; a
  closed session does not reopen on replay; submit is consume-once for
  drafted entries under the submission lock.
- No unexplained drift over the rehearsal window.

Proposed SLOs (not approved): 99.5% monthly API availability,
p95 read under 300 ms, outbox age under 150 s, zero unexplained
reconciliation drift, batch restart within 5 minutes.

Rollback:

- Validate rollback permission and current authority before effects. Acquire
  verified source/target writer exclusion and establish a stable replay boundary.
- Replay Agency changes through lineage and reconcile the complete domain,
  including revisions, approvals, references and immutable statements. Restore
  legacy authority atomically only after reconciliation succeeds. Hold exclusion
  through commit and continue rejecting writes on the non-authoritative side.
  A flag change or database restore alone is not this rollback procedure.
- Limits: a statement already shown to a reviewer is not unissued; a
  merchant invoice draft already created is not deleted by this
  rollback; capture versus send stay distinct. Historical evidence is
  never re-chained. Authority `removed` has no rollback edge.
- Rehearse on a staging clone before any production cutover.

Proposed gates (operator approves G1, G4, G5 and G7):
G1 design → G2 expand → G3 shadow (clean reconciliation for 3
consecutive days, proposed) → G4 rehearsal → G5 cutover → G6 one
overlap release → G7 removal. G1 design is accepted; later gates still require
their own qualification and approval.

## 8. Threat-model inputs

A dedicated Slice 4 threat model is later work. Inputs from this
design:

| ID | Abuse case | Boundary | Proposed mitigation |
| --- | --- | --- | --- |
| S4-T1 | Assignment grants a Discovery workspace or roster membership | Entitlement | Separate types, commands and tables; denial tests both directions |
| S4-T2 | Accepted time is treated as settlement or moves money | Settlement wall | `acceptTimeSubmission` and `issueStatement` do not call the payment engine; an issued statement does not imply settlement |
| S4-T3 | Cross-person time read or submit | Assignment | Fresh assignment entitlement on every read/write; foreign entries refused on submit |
| S4-T4 | Cross-tenant engagement or membership read | Tenant | Tenant from the authenticated principal, never from a tool argument |
| S4-T5 | Administrator role shortcuts record/review checks | Assignment | Preserve the host rule that admin is not a bypass; parity tests |
| S4-T6 | Client membership mints an employee or client role | Membership | Policy-only move; no role grant; subject-binding deny tests |
| S4-T7 | Privilege inheritance through shared Person or Organization | Links | Links are not grants; Field Guard remains on coordinator paths |
| S4-T8 | Migration-time exposure of financial or personal fields | Markings | Unmapped marking fails the batch; exact source seconds and billable are `financial`; snapshots and bindings retain their reviewed protection |
| S4-T9 | Replay or double submit creates a second submission | Ceremony | Idempotency key plus consume-once under row lock; second run is a no-op |
| S4-T10 | Statement rewrite of historical approval | Snapshots | Approval history and snapshots copy exactly; historical Audit Chain rows are never rewritten |
| S4-T11 | Commercial feed smuggles Discovery, invitation or payment facts | Projection | Allowlist intersection; unknown fields ignored |
| S4-T12 | Shadow-state Agency records used for authorization | Authority flag | Host adapter is the only reader of the flag; Agency reads stay off until `agency` |
| S4-T13 | Enabling dormant `chronicle_client_access` as a shortcut | Host | Explicit non-dependency; Slice 2 already forbids enablement |
| S4-T14 | Merchant invoices relabeled as `agency_statement` | Statement/invoice boundary | Invoice lifecycle belongs to Agency, but needs its own contract and verified transfer (§10.4) |

Residuals for the later threat model: host timer-attribution tokens,
identity-provider outage during accept, mixed coordinator credentials
(already refused by Discovery eligibility), and feed consumers that
still serialize `wl_time_*` type names.

## 9. Test-parity list

Maintain the class-level test-parity map in the host migration record.
Removal is blocked by any unmapped test without a reviewed reason. The table
below identifies behavioral cases and proposed destinations; it is not a
host acceptance receipt.

| Legacy scope | Behavioral cases to port | Agency or host-adapter destination |
| --- | --- | --- |
| `chronicle_time` engagement | Create/update preserves id/UUID/revision; client binding required where applicable; valid absent internal bindings preserved; mapped terminal states remain terminal | Engagement actions + migrate reconciliation |
| `chronicle_time` assignment | Record versus review is assignment-scoped; administrator flag does not shortcut; offer creates no access grant | `offerAssignment` / `acceptAssignment` + access-decision parity |
| `chronicle_time` entry/session | Timer open/close/void; drafted entry seconds/billable; session is not a submission | Time session/entry writes + migrate |
| `chronicle_time` submission | Submit consumes drafted entries once; foreign entries refused; approval history exact; acceptance is not settlement | `submitTime` / `acceptTimeSubmission` |
| `chronicle_time` statements | Exact frozen body/source bytes, historical approved entry IDs/VIDs, integer-second quantities, engagement membership, verified client anchors and challenge receipts; snapshot is not an invoice | `issueStatement` + payment-engine boundary tests |
| `chronicle_client_auth` membership | Subject-binding; deny semantics for missing and existing identifiers; no broad employee or client role grant | Client-membership policy + host auth adapter |
| `chronicle_api` business feeds | Allowlisted commercial-account fixtures stay green; Discovery and payment facts absent | Host transport + Agency projection |
| Host identity / private files | Identity deactivation and rebinding deny time reads; File Gate UUID still authorizes delivery | Existing identity adapter + File Gate, not copied |

Discovery and workforce tests in this package remain the Slice 1 and
Slice 2 suites. Slice 4 design must not change their outcomes.

## 10. Open operator decisions

This list is proposed, not a G-gate checklist that records approval.

1. Confirm `agency_*` engagement/time types with ID-preserving copy and
   lineage. The copy method, type set and owning submodule are accepted; current
   source mappings and protected target storage still need qualification.
2. Whether Slice 4 is one authority-register row (`engagement`) or
   three (`engagement`, `client_membership`, `commercial_feed`).
   Machine names `legacy` / `shadow` / `agency` / `removed` are already
   shipped by agency#27; do not fork them.
3. Client membership representation: a new Agency object distinct from
   Slice 2 roster `agency_membership`, a membership kind on that type,
   or policy-plus-entitlement with no extra entity. This document does
   not add a record type.
4. Statement versus invoice-draft placement: `agency_statement` copies
   pinned/approved snapshots only. Merchant invoice lifecycle belongs to Agency;
   existing host drafts retain authority until their own transfer is verified.
5. Commercial-feed audiences and cutover: wait until Slice 2, Slice 3
   and engagement sources are `agency`, or allow a read adapter earlier
   that still treats host rows as authority.
6. Time-session history is settled: preserve every source revision and its
   author/time metadata. Qualify one open timer per contributor, including
   across assignments; a source timer is not a revisionless target.
7. Public refusal strings for cross-person submit and closed
   assignments: preserve host strings via the host adapter, or adopt
   Discovery's closed/`not_found` shape.
8. Schedule each transfer after its technical prerequisites and host acceptance
   are met. Deployment windows and change freezes belong in the installing
   host's operational plan, not this package.

## Out of this change

No record types, services, routes, permissions, configuration schema,
copier plugins or unregistered PHP scaffolding. Expand implements the
accepted ontology subset after its required security and qualification
checks, preserving reviewed workforce identity/person links and client
organization bindings. Source authority stays legacy until later gates pass.

### Retained command receipts

An adapter can use `retainedCommandReceipt()` to return the original ID, UUID
and revision when a client retries a migrated time command. The adapter verifies
the original argument digest, actor, source receipt and revision mapping. The
provider checks the selected target revision, current work authority and field
visibility in an owned transaction. A timer stop retains the owner's recovery
access after assignment withdrawal. A timer start requires a current contributor
assignment.

### Public statement feed

After verifying the client and every engagement in a frozen statement, a host
can call `PublicStatementProjection::statement()` with its public document ID,
creation timestamp and authorized snapshot. The result includes the frozen group
titles, public summaries, dates, time quantities and recorded presentation
language. The host owns authentication, field access, pagination and custody.
