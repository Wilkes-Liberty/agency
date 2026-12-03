Registers internal opportunity and activity storage. Enabling it copies
no host data and transfers no CRM authority. Entity access is denied by
default. Access-checked entity queries return no rows while stored
records exist. There are no routes, forms, Views or menu links.

Native opportunities have an ordered, revisionable `contact` field whose items
carry `kind` (`person` or `organization`), `target_id` and `target_uuid`. IDs refer
to native roots; source IDs belong in migration lineage. The tuple distinguishes
different root kinds with the same integer ID and preserves ordering and repeated
links. It does not load referenced entities or imply permission to read them.

The field validates complete tuples, known kinds, positive IDs and nonblank
UUIDs. Drupal storage does not automatically run validation on every save:
qualified preflight and business writers must validate, verify all three identity
components and enforce current authorization. Existing mapped writers that assume
a single `entity_reference` target are not qualified for these tuples.

Run database updates on existing installations to install the dedicated current
and revision field tables. The additive update leaves existing opportunity rows,
revision selection and unrelated values unchanged; it assigns no contacts to
historical records. Repeating the update preserves existing links. Fresh install,
populated upgrade and revision behavior pass the installed-module checks on
Drupal 10.6/PostgreSQL and Drupal 11.4/PostgreSQL and MySQL.

This field transfers no source data or authority. Existing `organization_uuid`
remains a distinct relationship; it is not inferred from display text or the
first organizational contact. Full native pipeline history mapping and business
writer adoption remain separate work.

Native records also store optional CRM values, identity companions and revision
author/log metadata through `NativePipelineFields`. Update `10002` preflights both
installed entities and every addition before adding missing storage. Existing
scalar values, revisions and default-revision selection remain unchanged; added
values stay null until explicitly supplied. A retry accepts matching completed
additions. Recovery from interruption inside an individual database schema
operation is not claimed.

Document and originating-content references store an explicit provider entity
type, positive ID and nonblank UUID without loading provider content. Qualified
writers must validate those tuples, reconcile their identities and verify that a
selected document revision belongs to that document. User identity companions
likewise require reconciliation; a stored locator grants no access.

`next_action_at` retains a UTC datetime string and `expected_close_date` a calendar
date string, both with the source's 20-character capacity. Date semantics remain
a writer/preflight responsibility. Ordered external keys retain duplicates.
Revision authors and log messages are never inferred for old records; an explicit
anonymous author ID of zero is preserved. The complete property-marking map is
available from `NativePipelineFields::markings()`, with private opportunity titles
classified confidential and operator identities personal.

Activity summaries use core `string_long` storage. Occurrence times remain epoch
seconds, now stored as signed `integer(size=big)` with explicit UTC bounds for
years 0001 through 9999. This deliberately changes the old timestamp typed-data
and formatter contract; a native adapter must convert canonical source UTC
strings strictly and must not pass an ISO date directly into the integer field.
Update `10003` widens the existing base and revision columns without changing
stored values, including nulls, zero and pre-1970 timestamps. It requires 64-bit
PHP. Both field contracts are checked before any schema operation; completed
updates can be repeated, but interrupted individual DDL recovery is not claimed.

These additions do not yet qualify the native provider. Source-history projection,
strict datetime conversion, identity reconciliation and business writer adoption
remain separate work.

Ratified source, stage, restriction and activity labels live on
Vocabulary. TYPES lists agency_opportunity and agency_activity only;
Optional commercial contacts register a separate private root; they do not join this generic record/search surface. ToolOperations adapts named inputs
to a payload that preserves omissions and retry keys. Unknown inputs
fail closed without dumping caller payload. Search metadata indexes
opportunity and activity through an explicit projection. It does not
read notes, labels or unrelated entity types.

Default contact-policy, records and contact-match ports stay unavailable
so legacy remains the only writer. Missing and foreign records share
not_found without an entity payload. A claim never creates an
opportunity. OperatingRuns lists steward, intake, delivery and
renewal seats with typed claim, context, submit and fail inputs.
Those seats are not ToolOperations finance, marketing or outbound
seats. Unknown action keys fail closed without dumping payload.
The deny-closed operating-run hatch never claims a live run.
CommercialRoutes matches opportunity, activity and
agency_commercial. route names only. Host CRM route prefixes stay
host. Optional cache metadata records the route on a hit and a miss.
The deny-closed private-search hatch never echoes query text or
client account numbers. Live search indexes stay host.
Operating seats are not portal roles. Unbounded owner scope and
unknown seats fail closed. Machine credentials never inherit human
grants. Seat-provisioner and account-issuance hatches stay
unavailable. Live identity issuance stays host.
ContactEmail, OperatingSchedule and OperatingDraft are value
objects and are not runtime services. Activity is revisionable
(accepted vault D4) even though the ontology draft marks it not
revisionable. Opportunity amount is stored when supplied and is never
given a default.

InstructionReleasePolicy, PipelineStagePolicy, IntakeDraftPolicy and
InquiryReviewPolicy are storage-free refuse/retry contracts for the
remaining S3 CRM kernel tests (InstructionReleaseTest, PipelineTest,
IntakeDraftTest, InquiryReviewTest). HTTP, Webform, Jira, Views and
Gin stay host.

PipelineTransitions serializes reasoned backward corrections as well as single
forward exits. Same-stage writes, skipped forward exits, stale revisions and
moves from won are refused. Holding-state resumption uses the last active
revision and cannot bypass unfinished exits.

InquiryDrafts treats a null claim as a completed no-op only for an unmatched
activity-on-linked-only source. It commits a skipped receipt so a later contact
or policy change cannot draft that source. Claim adapters return null for no
match or hint and throw on operational failure; failures remain retryable.

AccountNumbers is an explicitly constructed writer for existing revisioned
content records. The caller supplies the entity type, bundle, number field and
registry and request-binding tables, plus current issuer permission, subject eligibility, prefix,
immutable identity and required evidence callbacks. Register `assertSave()`
on the mapped record's presave and `retire()` on its deletion; both must use
the same writer instance as `issue()`. Evidence must join the same database
transaction. Issuance creates a new revision. The presave guard holds the same
subject-row lock through the enclosing SQL save transaction, preventing a stale
ordinary save from erasing a concurrently issued number. The host retains field
read permissions and user-facing controls.

The registry contract preserves `profile_uuid` as its historical subject UUID
column. It also requires a serial primary `id`, unique nullable
`canonical_number`, unique non-null `idempotency_key`, `issued_at`, `issued_by`
and nullable `retired_at`. Subject UUIDs are unique. Registration preserves
legacy display values while reserving their trimmed uppercase uniqueness key.
The request-binding table requires a `request_key` varchar(64) primary key and
a non-null `subject_uuid` varchar(128). Every successful actor/request key binds
to its subject, including a retry with a new key and a registered legacy account.
The registry retains historical first-key bindings; do not invent a request-key
backfill. Both tables and required evidence share the issuance transaction.
The writer installs no schema or service and does not replace the unavailable
account-issuance hatch or grant business authority.

Account issuance and account presave guards invalidate persistent entity cache
after acquiring their subject row lock. Current eligibility and immutable
identity checks cannot reuse a snapshot from before the lock.

Pipeline stage changes and activity retries also invalidate mapped entity caches
before reading the serialized current state. Current stored authorization and won
identity remain authoritative after another connection changes a record.
RecordSaveGuard owns mapped storage presave invariants for direct writes,
imports and controlled commands. Its adapters supply current authorization,
parent policy and required transactional evidence. Trusted operation context
never comes from entity input. See [the storage save guard](../../docs/RECORD_SAVE_GUARD.md).
RecordValidation owns mapped commercial record invariants over real Drupal
fields. Current owner eligibility, mapped reference access and provider metadata
checks are required adapters. It grants no write or document authority. See
[record validation](../../docs/RECORD_VALIDATION.md).

OpportunityConversion owns atomic opportunity wins and contact linkage through
explicit identity, signed-document, account and evidence adapters. It creates no
users or payment instructions. Exact retries retain the original receipt;
current access and client eligibility still apply. See
[Opportunity conversion](../../docs/OPPORTUNITY_CONVERSION.md). Native pipeline conversion and controlled person/Organization
client linkage use the [native conversion contract](../../docs/NATIVE_CONVERSION_WRITES.md).

`RecordEdits` supplies mapped revision-checked ordinary edits through explicit
current-authorization and guarded-save/evidence adapters. It preserves installed
storage and field allowlists; it registers no replacement service or authority.
See [the record edit contract](../../docs/RECORD_EDITS.md).

The explicitly constructed [billing instruction writer](../../docs/BILLING_INSTRUCTIONS.md)
records immutable one-off instructions, held dispatch and required audit through
mapped storage and current source adapters. It does not execute payments or issue
invoices, and current enrollment remains limited to test environments.

InquiryDraftRecords owns receipt-derived record bounds, contact attribution and
current inbound flags through the existing draft-record interface. It requires the
caller transaction and guarded host persistence. See [the intake record contract](../../docs/INQUIRY_DRAFT_RECORDS.md).
BillingReviews owns mapped append-only commercial approvals and revocations,
with current evidence/reviewer checks and required transactional audit adapters.
It executes no payment. See [commercial billing reviews](../../docs/BILLING_REVIEWS.md).

Current signed-source qualification is available through explicitly constructed
`SignedBillingEvidence`; see [its mapping and authority contract](../../docs/SIGNED_BILLING_EVIDENCE.md).

[OperatingRunQueue](../../docs/OPERATING_RUN_QUEUE.md) provides explicit durable
queue composition without activating the default operating-run hatch.

## Reviewed contact merging

`ContactMerge` owns the reviewed diff token, deterministic row locks, portal-link
protection, restrictive contact-policy propagation, ordered opportunity reference
updates, claim reassignment and retained loser revision. Exact retries require
current authorization and emit no duplicate revision or merge evidence.

Hosts explicitly supply installed revisioned contact/opportunity types, the claims
table, preview fields, current operator authorization, guarded revision persistence
and required same-connection evidence. Default services grant no merge authority.
The writer joins caller transactions and clears cached observations after rollback.
Persistence cannot replace reviewed field values or identity; ordinary Drupal
empty-item cleanup and revision metadata changes are accepted. No external effect
belongs in these callbacks. Historical source copying and native commercial contact
storage are separate responsibilities.

## Exact contact lookup

`ContactLookup` projects exact email matches from an explicitly supplied contact
storage type. Duplicate keys and role mailboxes never authorize an opportunity
or marketing; dotless suggestions remain review hints and select no contact.
Merged losers are excluded. The reader refreshes entity caches before evaluating
current restrictions and portal-link metadata. This internal reader grants no
transport permission, creates no records and binds no principal. The host keeps
source submission validation, immutable claim capture and authorized review UI.

## Immutable source claims

`ContactClaims` owns claim capture and bounded private reads over an explicitly
mapped contact type and claims table. Its source callback locks and reloads an
eligible stored submission in the same transaction, returning only the original
source token and declared business values. Webform eligibility remains a host
adapter. A changed exact contact selection while acquiring its lock refuses.
That re-check locks the current exact-match rows and compares revision,
restriction, mailbox, client link, label and organization, so a MySQL
snapshot cannot keep a stale or no-longer-unique contact. Ambiguity and
hints never select an identity. The first source-event claim is
retained on retries, and a caller rollback removes a pending insert.

Claim readers supply current private-read authorization, checked before and
after the bounded query. The host must refresh the current account and status;
an earlier request account is not proof of continued access. Claim capture
creates no contacts, opportunities, client principals or Discovery grants.

`ContactFieldDefinitions::recordFields($mergeTarget)` supplies the complete
source-compatible contact value definitions. The caller keeps its identity and
revision metadata, entity registration, access policy and client-selection
handler. The factory preserves field storage, validation, vocabulary, widgets
and read-only attribution; it does not classify contacts, copy history or
register a native provider. `build()` remains the narrow typed email, phone and
address contract for existing storage upgrades.

`PipelineFieldDefinitions` supplies revisionable opportunity and activity values
with explicit consumer-owned reference targets. Consumers retain entity identity,
access rules, installed field names, integration labels and selection handlers.
The factory preserves form widgets, validation, vocabulary and immutable intake
attribution. Document and content references do not transfer ownership. Defining
these values does not register native storage, move history or infer financial
values absent from the source.

## Optional private contact roots

[Agency Commercial Contacts](modules/agency_commercial_contacts/README.md)
registers person-shaped commercial storage separately from the workforce
Organization root. Both require qualified shared identity allocation and deny
writes by default. Historical copying and native business commands remain open.

## Capability planning

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the complete domain
scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change this module's current storage or service ownership.

Reviewed conversion adapters may retain `ConversionPreparation::documentProof()`
inside the caller transaction. Check `verify` before account issuance and
`stable_verify` afterward: the latter permits the account profile update while
retaining the reviewed identity, profile ownership, SOW and private-file bytes.
Keep the opportunity-before-subjects lock order and the original transaction
boundary through both checks. These proofs grant no action permission.
Compare reviewed values to the returned `binding` and `subjects` identities,
which come from the verified provider reads, rather than loading them again.
