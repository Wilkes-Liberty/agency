# Agency Engagement

Agency Engagement provides refusing access ports, a storage-free review policy,
an internal statement preservation preflight, private client-access journals and
native revisioned engagement/time records and immutable issued statements.

This submodule owns the Slice 4 engagement and time boundary named by
G-ONT. Enabling it registers refusing ports and a storage-free review-path
policy plus empty private SQL journals and six revisioned time record types.
It grants no permissions, copies no host rows and transfers no authority.
The native command service requires an explicit current-identity and atomic
evidence adapter; its default adapter refuses. See [native time](../../docs/NATIVE_TIME.md).

## Assignment readiness and decline

`offerAssignment` accepts an optional list of required credential kinds:
up to 20 distinct published terms of the `agency_credential_kind`
vocabulary, stored on the assignment's `required_credential_kinds`
reference field. `acceptAssignment` evaluates the
`participant_ready_for_assignment` criterion inside its transaction
through `agency_workforce.readiness` (`lockedReadinessFor()`), which
locks the credential rows it reads until acceptance commits. An unmet
requirement refuses with
`AssignmentNotReady` and the reason `participant_not_ready`; nothing is
written. Readiness is never stored. When `agency_workforce` is not
installed, the criterion cannot report ready and acceptance is refused.

## Assignment authority for other modules

`agency_engagement.assignment_authority` implements
`Drupal\agency\Assignment\AssignmentAuthorityInterface` from the base
module. It answers, inside the caller's transaction and with locking
reads, which person an assignment names, whether it is current (accepted
on an active engagement) and whether a person holds an accepted reviewer
assignment on the same engagement. Retained assignments read as not
current because their custody proof needs the time environment. Expense
uses it for `approver_reviews_engagement`. Outside a transaction it
throws `LogicException`.

`declineAssignment` moves the current offer to the terminal `declined`
state for the participant it names, at the inspected revision. It follows
the other assignment commands: current identity, the participate
permission, exact retry receipts and required evidence in the same
transaction.

The module now depends on core Taxonomy for the requirement field.
`agency_engagement_update_11013` enables Taxonomy when needed and adds
the empty field; existing offers gain no requirements.

The ports named from the proposed time-transfer reads are:

- an engagement and assignment reader
- a time-submission review port
- a statement-snapshot reader

Each port refuses. Signatures take a synthetic identifier only. They do
not represent client membership, statement versus invoice placement,
time-session revisions, feed audiences or authority-register rows.

`ReviewPathPolicy` encodes only the confirmed 2026-09-19 review-path
rule restated as Slice 4 G1 D7: deny self-approval; require both an
assignment and an explicit review permission supplied as booleans; refuse
amendments to an already approved submission; pin exact entry revision
ids; bulk approval is all-approved or a conflict list, never partial.
A time actor is never derived from a Discovery entitlement.

## Deny, replay and timeout

`EngagementActionPolicy` is storage-free. It does not register record
types. Tenant comes from the principal. Cross-tenant and missing-object
reads use the Discovery body `{outcome: refused, reason: not_found}`.
A hatch principal with no tenant is `missing_tenant_claim` and is not
renamed to `not_found`. `offerAssignment`, `submitTime` and
`issueStatement` may be provisioned; they mint no Discovery relationship,
roster membership, CRM contact or opportunity. `submitTime` with a
foreign entry keeps the host time-door `{error: denied}` and does not
invent a time-specific `not_found`. `issueStatement` and
`acceptTimeSubmission` do not call the payment engine. An administrator
flag is not a review assignment. A consumed or expired submit key is
`not_found` and issues no second financial claim. Membership grants do
not mint employee, contractor or extra visitor roles, or create a user,
profile, engagement or Discovery relationship.

Tracker URLs, project refs, gateway class names and tenant hostnames stay
out of this package.

## Time input, commercial projection and membership

`TimeInput` normalizes duration and interval provenance without tracker
identifiers. Unknown keys are refused rather than copied. Host adapters
may still accept tracker context.

`CommercialAccountProjection` emits only account number, billing legal
name and payment-method label from a caller-supplied record. Tax,
address, contact, terms, instruments, financial totals, opportunities
and entity dumps stay unread. Host GraphQL and Profile transport stay on
the adapter until a later pin.

`ClientProfileProjection` composes the portal `clientProfile` feed:
company name, tier, account-manager label plus the commercial-account
scalars. It is not `personProfile`. Forbidden invitation, opportunity,
tax, pay-rail and payment-engine keys are stripped. Host GraphQL and
OIDC stay on the adapter until a later pin.

`PaymentReadPolicy` and `PaymentCollectionPolicy` evaluate host-supplied
current buyer and billing facts for payment-read projections. They return
only `allow`, `deny` or `unavailable`. They do not call Moneta, create
obligations, prepare PaymentIntents or allocate receipts. GraphQL, OIDC,
authmap, flood and audit stay on the host adapter until a later pin.

`ClientMembershipPolicy` maps configured group paths to visitor roles,
refuses missing groups and privileged accounts with reasons that are not
`not_found`, never revokes a visitor role the claim no longer carries,
and ignores staff roles in the host map. The OIDC ceremony stays on the
host adapter.

## Statement preservation preflight

Use `StatementPreflight` with a reviewed `StatementSourceInterface` adapter
inside a stable writer-fenced snapshot. Bind the reviewed source namespace
when constructing the preflight. It qualifies an issued statement by its
original kind and serial ID and checks the namespace before reading replay
slots. The inverse returns the original statement row, including exact JSON
bytes. The sorted engagement membership identifies the index rows. The typed
projection retains source-list
order independently from group and line order. It requires historical approval
and bill-to evidence for the actual pinned revisions, including client
Profile ownership at issuance.

The preflight recognizes absent presentation and frozen presentation versions
1 and 2. It checks their structure and keeps the stored prose and formatting.
A separate challenge projection keeps the original receipt identity, actor,
retry key, reason, digest and time. Replay checks compare the source serial slot
and both challenge keys. They refuse occupied invoice IDs and conflicting rows.

Snapshots and challenge data require protected handling. The preflight has no
registered entry point. Access to the statement reader continues to refuse until
its client and reviewer authorization policies are qualified.

## Private time command session

`TimeCommandSession` owns the transaction, current-authority-before-retry
ordering, scoped receipt lookup and changed-input refusal for installed private
time commands. Supply the shared database connection, trusted receipt table,
transaction-lifetime serialization lock and cache invalidation callback.

Each operation supplies current actor, permission and assignment authorization
under that lock, followed by its mutation and required local evidence on the
same connection. A retry is scoped by actor, operation and opaque key; it does
not confer access after current authority has been withdrawn. Failed mutations
or root commits roll back the receipt, records and evidence before resetting
mapped caches. Before committing, receipts must round-trip exactly through the
same bounded JSON representation used for replay. Float types are preserved;
objects and results exceeding the supported nesting depth refuse and roll back.
A caller-owned outer transaction remains provisional: this
owner releases its savepoint and the caller still owns final commit, rollback
and associated cache cleanup.

This owner does not register entity providers or migrate existing records.
Installed record types, assignment reads, locks and signed evidence remain
explicit adapters. The real-storage kernel cases cover replay, revoked access,
changed input, actor separation, evidence rollback and recovery, nested rollback,
invalid scope and PostgreSQL deferred root-commit failure. The database-specific
case is explicitly skipped on MySQL; all other cases execute on both databases.

## Local client request journal

`ClientAccess\RequestJournal` owns immutable request/retry identity, minimized
local inspection, preparer receipts, expected-revision cancellation, suspension
and bounded denial-evidence recovery over
explicitly installed PostgreSQL or MySQL tables. The host supplies current
command authorization, the reviewed proposal payload, required transactional
evidence and wall time. The request key is unique; concurrent new preparation
may refuse until the winning transaction finishes, after which an unchanged
retry returns its original ID without another evidence row.

Cancellation revokes pending access and active/consumed generations, cancels
queued work and persists immutable denial intent before attempting audit
delivery. The delivery attempt has its own savepoint so a database error does
not poison the surrounding denial commit. A transaction-wide deadlock is
propagated for a complete command retry; it cannot return cancellation success.
Suppression requires a successful rollback to the original SQL savepoint.
Reviewed payload encoding preserves decimal types and rejects lossy round trips.
Older queued audit intents keep the
grant's pending marker set. Caller-owned outer transactions remain provisional.

Suspension uses that same proven SQL-savepoint delivery boundary and preserves
its original actor, decision time and version on repeated denial. Audit recovery
locks the request and drains at most 100 queued denial intents. It acknowledges
only complete transactional evidence, retains the pending marker while older
intents remain, and refuses malformed retained payloads. Recovery cannot send
mail, queue a new delivery, approve a request or restore access. The host must
supply current management authority for both `suspend` and `drain` commands.

This is an internal mapped-storage owner, not a public invitation endpoint or
a complete invitation coordinator. Hosts still own configured language/package
policy, provider-pinned identity lookup, transport integration and presentation.
Approval, issuer/subject acceptance, dispatch and per-read entitlement decisions
require their existing qualified owners. Installing Agency creates no client
request tables, enables no host module and sends no notification.

## Private entry reads

`TimeEntryReads` owns bounded listing and historical revision selection through
explicit installed entity/base-column mappings. Supply the shared transaction
lifetime serialization lock, current account permission reader, current
engagement/assignment guard and private projection. Parent authorization precedes
entry locking. A revision must belong to the currently authorized entry; a known
revision ID never supplies access. Listings preserve engagement, contributor,
voided and cursor bounds, with a maximum of 100 results.

Configure PostgreSQL READ COMMITTED before starting the caller transaction.
On MySQL the reader requires ownership of the root transaction and explicitly
sets READ COMMITTED for that transaction only. Nested MySQL reads are refused:
session isolation variables cannot verify a transaction-only override. This
does not change the session default. Repeatable snapshots are refused because
they can retain obsolete private values after waiting for current writer exclusion.
The reader reloads persisted entities, pins both current entity and physical
base-row state, invalidates and reloads selected historical revisions, and
rechecks authority/source before returning. Failed projections
or root commits roll back the owned scope and invalidate mapped caches. A
PostgreSQL caller-owned outer transaction remains provisional. It registers no providers,
grants no permissions and does not change installed record authority.

## Current client access reads

`ClientAccess\AccessReads` reads an explicit installed identity, grant, request,
approval and invitation-generation table map. Protected reads require a verified
binding, matching request revision/digest approval, an active grant and a consumed
generation. The host supplies current account/profile eligibility and qualifies
any simulation mode before calling. Production reads exclude simulation rows.
Delegated reads additionally use the host's current configured issuer and UID.
Each call re-reads current records; no permission result is cached. Queries
bind the intended UID and evaluate qualifying active grants, so an old denied
grant cannot mask another eligible profile. Issuer and subject matching is
byte-exact even when the underlying SQL collation is case-insensitive.

Use autocommit or PostgreSQL READ COMMITTED. Caller-owned repeatable snapshots
are refused because they can hide an independently committed revocation.
Nested MySQL reads are refused because session settings cannot establish a
transaction-only isolation override. Refusal does not commit or roll back the
caller's transaction.

The minimized invitation display preserves its existing subject-only contract
and closed status vocabulary. It does not authenticate a subject, consume a
token, grant access or perform transport effects. Storage or policy failure
returns unavailable/denied for status and delegated projections; direct protected
reads propagate failures. A consumed invitation remains readable under its
current grant after the original invitation expiry; expiry limits acceptance,
not an already established grant. No table, route, identity provider or authority
is installed or activated by constructing this reader.

## Local verified-inbox association

`ClientAccess\AssociationJournal` turns one verified pending inbox item into
an associated draft on explicitly mapped request, inbox, identity and outbox tables.
It verifies the expected request revision and configured origin, preserves exact
issuer/subject bytes and refuses conflicting retained identity links. Ambiguous
signals refuse. Current prepare authority is checked after locks and after the
host context callback; current locking reads also see bindings beyond an older
MySQL snapshot. Association requires PostgreSQL READ COMMITTED or an owned
MySQL root transaction set to READ COMMITTED; unsafe enclosing snapshots refuse
without completing the caller's transaction. Current authority is rechecked
after evidence writes. Draft and inbox state commit with required evidence; a
supported enclosing PostgreSQL transaction remains provisional.

An immutable preparation receipt retains the original retry digest and actor
in the existing outbox before association changes the current revision digest.
Exact original preparation retries use that receipt; changed payloads, another
actor or a corrupt reserved receipt refuse. The receipt contains only digests
and actor identity, not a second private payload. Associated payloads preserve
float types and must survive an exact JSON round trip.

The host authenticates inbox signals, checks account/profile eligibility and
external identity-map collisions, and supplies the validated complete payload.
Association never matches by mailbox, creates an identity link, submits or
approves a request, sends a notification or grants access. The journal installs
no tables or providers.

## Local client notification journal

`ClientAccess\NotificationJournal` persists authenticated capture events,
operator transport observations and synchronous send receipts over six explicitly
mapped installed tables. It sends nothing, consumes no invitation and never
activates a grant. Current host authorization is checked again after row locks;
operator observations require a positive, stable actor. The host authenticates
capture signatures and supplies its exact expected transport reference. Provider
payloads do not supply authority.

Event identities and receipt digests retain their existing capture/SMTP formats.
The worker captures its request revision, operation fence, generation and exact
queued outbox IDs inside the generation transaction, before sending. A receipt
may complete only that same attempt and its still-queued captured rows; a late
receipt cannot complete a new approval. Notification state and required evidence
share one transaction. Late synchronous results preserve an already observed outcome;
terminal failures and bounces cannot be overwritten by stale capture events.
Operator evidence remains recordable after cancellation or a pilot window ends.
Locking current reads preserve those decisions under MySQL repeatable-read
snapshots. An enclosing transaction remains provisional until its owner commits.

## Local client approval journal

`ClientAccess\ApprovalJournal` owns submission, separate approval revisions,
terminal-grant reapproval and known pre-dispatch retry intent through an explicit
installed-table map. Hosts supply current command authority, original-actor and
material-context validation, policy identity, transactional evidence and wall
time. Approval creates pending reservations and queued local work; it never
creates an active grant, sends mail or calls an identity service.

Request state and expected revision are checked under the shared request lock.
Unique User/Profile reservations and required evidence share the transaction.
Reapproval requires terminal denial with persisted evidence, no unknown delivery,
and a matching reviewed context digest for a replacement request. It revokes old
active/consumed generations and records a new decision while access stays denied.
Retry requires a still-current approval and a known failed operation with no
previous generation. Approval validation rechecks the original approver and
expiry after host validation; a stale caller snapshot cannot override current
request revision, digest or denial.

Use PostgreSQL READ COMMITTED, or let the journal own a MySQL READ COMMITTED root.
Caller-owned MySQL transactions and PostgreSQL repeatable snapshots are refused.
Nested PostgreSQL results remain provisional until the caller commits. All
positive writes and required evidence roll back together on failure. This helper
registers no provider, installs no tables and changes no storage authority.

### Invitation acceptance journal

`ClientAccess\AcceptanceJournal` consumes an existing invitation, verifies its
existing identity link and activates its pending grant in one shared transaction.
The caller supplies explicit table mappings, current principal and approval
checks, execution mode, clock and required evidence. GET, wrong identities or
modes, expired/revoked/consumed generations and changed callback context refuse.
Evidence failure rolls back every state change. PostgreSQL callers require
READ COMMITTED; MySQL calls own a READ COMMITTED root transaction. Callbacks
must supply compatible current-read policy and no external effects. Authentication,
identity binding, routes, CSRF and provider configuration remain host concerns.
The journal registers no provider and creates no tables.

## Fenced client dispatch and resend journal

`ClientAccess\DispatchJournal` owns the local phases around identity preparation
and notification transport. `begin()` commits one worker fence and lease;
`fail()` records a known pre-effect failure, conflict or unknown outcome;
`complete()` preserves an existing issuer/subject binding and commits a new
invitation with notification state `unknown` before returning. The worker then
performs transport and records its result through `NotificationJournal` using
the originating attempt captured inside that transaction. `resend()` supersedes
a known delivery at most three times; unknown delivery never permits a resend.
The existing opaque 32-character hexadecimal invitation format is preserved.

Hosts supply current approval/context/recipient validation, executor identity,
transactional required evidence and transport-reference calculation. Callbacks
perform no external effects. The journal rechecks stored inputs and authority
after callback boundaries; reference arguments cannot replace the generated ID.
The notification journal must use the same connection and records. Installed
identity storage must enforce unique user and issuer/subject bindings. The host
keeps identity-provider calls, transport, execution-mode policy and authentication.
A local unverified binding never activates a grant or creates an authenticated
session. Each phase requires its own READ COMMITTED root transaction; effects
must not escape an enclosing provisional transaction. MySQL composition with a
host's separate approval journal requires independent qualification.

An expired in-progress preparation is recoverable only through explicit recovery
with the current request revision, unchanged approval and no generation yet.
The journal records uncertainty and advances the worker fence before the host
verifies the existing provider operation; it does not retry fresh provisioning.
The expired-preparation display hint grants no execution authority. A late old
worker cannot complete or overwrite the new recovery attempt.

### Retained client Profile replacement

`ClientAccess\ProfileReplacementJournal` archives the exact prior request and
grant before submitting replacement Profile context for fresh approval. It
requires one retained terminal grant, one verified identity, current review
revision/digest, no competing preparation and no unknown invitation delivery.
The verified issuer and subject cannot change. Active or consumed invitations
are revoked; the grant remains suspended or revoked.

Hosts supply current Profile/account facts, original-Profile absence, current
operator authority, configured language and exact external authentication binding.
Required evidence uses the same database connection. The journal locks the
request before host context, checks immutable callback baselines and rolls back
history and business changes together on failure. It neither creates a Profile
nor reactivates access, and installation registers no new provider.

Profile replacement preserves the original preparation digest and requester in
an immutable retry receipt before overwriting current context. Existing inbox
association receipts stay unchanged. For earlier direct preparations, the first
retained context history supplies the original identity; corrupt receipts or
history refuse instead of adopting a later payload as the original retry.

## Hourly invoice drafts

`TimeInvoiceDraft` validates explicit merchant terms and builds immutable draft
bodies from current approved public entry projections. It prices exact seconds
in integer minor units, rounding half up independently per line. Initial drafts
require unclaimed billable work and an explicit public summary. Revisions retain
every previously claimed entry; work corrected to nonbillable remains as a zero
line. Duplicate entries, missing or foreign claims, private/extra line fields,
and unbounded rates or durations are refused. Output retains the established
person/task/date/ID ordering and does not contain a payment instruction.

Use `listUnbilledApprovedEntries()` to select lines for a new draft. It applies
billable status and existing invoice claims before paginating. The general
approved-entry list includes nonbillable work for statements.

The host must authorize the actor and engagement, lock and revalidate approved
entry revisions and claims, and verify the superseded draft's engagement and
bill-to identity. Pass the previous entry IDs from that stored draft, not from
request input. Keep those reads, immutable document storage, claim updates and
required evidence in the same serialized command transaction. Hosts also verify
configured language and freeze localized presentation. A calculated body is not
authority to bill, issue, send or settle it. This storage-free planner installs no
provider, entity, table or payment dependency.

## Installed client journals

The submodule installs ten private `agency_client_access_*` tables for requests,
context history, approvals, worker operations, invitation generations, notification
receipts, grants, identity bindings, evidence outbox and authenticated inbox events.
Opaque provider principals preserve case, Unicode and trailing bytes; MySQL uses
VARBINARY rather than padded text collations. Delivery references retain text
without an identifier-length limit. Request/state indexes bound inbox and outbox
lookups. Unique keys fence retries,
approval revisions, generation numbers and user/Profile/principal bindings.
These tables create no account, grant, provider service or public endpoint.
Construct the journals with the explicit subset of table names each requires.
Existing host tables and data are untouched.

Update 11001 adds the empty schema to earlier installations. It preflights every
table name before DDL and refuses any collision without altering its records.
An interrupted DDL update requires reviewed storage recovery before retrying;
existing tables are never adopted on name alone. Routine module or parent removal
refuses populated or missing journals. Retention and migration remain separate
reviewed operations; installing empty storage proves neither historical transfer
nor external identity or notification acceptance.

Dispatch and acceptance own current-read scopes. Composed approval validation
may use the same witnessed MySQL READ COMMITTED scope; arbitrary ambient MySQL
transactions still refuse, and approval commands cannot nest through this seam.
A live private savepoint witnesses the original scope so a completed or replaced
transaction cannot inherit its permission. Required evidence shares the same
connection and rolls back with acceptance; external delivery remains between
committed dispatch phases.

`TimeStatementSnapshot` builds ordered public statement groups and exact time
budget totals from fresh authorized entry projections. It refuses duplicate
entries, inconsistent work titles and fields outside the public projection.
Zero-second work and negative remaining balances stay exact. Hosts verify one
current client identity and approved revisions, then preserve the snapshot and
its sources atomically. Statements do not create invoice or settlement facts;
localized presentation and PDF rendering remain host adapters.

## Capability planning

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the complete domain
scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change this module's current storage or service ownership.

## Personal time

The `agency_engagement.personal_time` route serves `GET /agency/my-time`
with cookie authentication. It has no menu link and denies access by default.
To enable the page, configure the agency display name and replace the
`agency_engagement.personal_time_access` alias with a service implementing
`Drupal\agency_engagement\PersonalTimeAccessInterface`. Its `allows()` method
must check the account's current recording permission and native authority.
Check route access before offering a link. Keep the page out of shared caches.

Configure `agency_engagement.time_environment` separately. Inside the
serialized read, `actor('record')` must lock and verify current authority,
the active account and its person binding on the record connection. If the
binding or authority changes, refuse the read. Restore the denying alias
to withdraw the page independently of record ownership.

Contributors select an assigned engagement to see dates, durations and
statuses. Each page lists up to 50 engagements and 50 entries. Links use
`engagement`, `work_after` and `entry_after`. The page rejects account
selectors. Reloading repeats the authorized read without changing time records.

### Optional timer controls

To enable recording independently, replace the
`agency_engagement.personal_timer` alias with a
`Drupal\agency_engagement\PersonalTimerInterface` implementation.
Leave it disabled unless the site can reverse native timer writes. Check
authority and permissions in `allows()`. Return an opaque binding to the
current host, tenant, contributor and authority generation in `scope()`.
An empty scope disables the controls. The page resolves the binding during
the workspace read, so support nested reads on the same connection.

An open engagement offers Start timer to the assigned contributor. Start uses
the account time zone, with UTC as the fallback. A running timer takes
precedence even if the contributor is viewing different work. Stop preserves
the session for recovery without creating a billable entry.

The form posts only to `/agency/my-time/timer`. Its session CSRF token binds
the original action, target, time zone or revision, contributor scope and
retry key. In each command, recheck the supplied scope under the writer lock,
verify ownership and enforce revision rules. Resolve assignments from the
current contributor. Forward the same retry key through the site's command
and rollback records. Deny changed arguments on replay.
