# CRM transfer (Slice 3)

Status: **proposed transfer design with implemented package foundations**.
The accepted Slice 3 design is not a completed expand, authority or retirement
gate. The package registers revisioned `agency_opportunity`, `agency_activity`
and `agency_intake_submission` storage. Optional `agency_commercial_contacts`
and workforce `agency_organization` add private revisioned contact roots and a
typed Organization commerce component. Private source-claim custody now retains
pending and bound claim rows with exact source text and pinned native roots.
Root restoration and current-SQL reconstruction are implemented helpers.
`ContactHistory` orchestrates one complete contact population (person and
Organization roots, private commerce and scoped source claims) with joint
empty-or-exact fencing, inverse proof and retained lineage manifests; durable
host map persistence and production qualification remain outstanding.
Direct entity access remains denied;
installing these modules does not copy host records or transfer CRM authority.

The commercial and intake modules also provide explicitly constructed writers
and policies through mapped storage and host adapters. Their default container
services remain refusing implementations until an installation supplies its
qualified composition. See the [commercial module](../modules/agency_commercial/README.md),
[intake module](../modules/agency_intake/README.md),
[record edits](RECORD_EDITS.md), [conversion](OPPORTUNITY_CONVERSION.md),
[storage guards](RECORD_SAVE_GUARD.md) and [quarantine receipts](QUARANTINE_RECEIPTS.md).
These implemented boundaries do not establish contact splitting, installed
consumer adoption, complete source-field coverage or real-data transfer.

ID-preserving transfer Option A (copy plus lineage) remains the decided design.
The transfer tables below describe target responsibilities and acceptance work;
they are not proof that a generic registered schema preserves every host field.
The source inventory and verification receipts belong to each installing host's
migration record. The [ontology](ONTOLOGY.md) is design context, not a substitute
for those receipts.

The document distinguishes **observed** Agency Discovery and host-adapter
behavior in this package from **proposed** Slice 3 transfer. Slice 3
rows below describe proposed transfer responsibilities. Row ids S3-L1–L6 are
this design's labels, not ontology machine names. Draft ontology names are in
`ontology/ontology.yml`; they are not an implementation contract until a
Slice 3 G1. Host source and runtime consumers remain **unverified** until the installing
host completes their qualification.

No tenant name, policy period, operating record or credential belongs in
this package. Host identity, File Gate, Field Guard and Audit Chain remain
independent dependencies. Enabling `agency_staff` still creates no
relationship, account, role or invitation, and sends no message. This
transfer design does not itself install a copier or change authority.

## 1. Responsibilities in scope

Inventory CRM, business form policy and service-intake responsibilities,
callers and tests before expansion. Keep the host contact-policy dependency
explicit until its replacement is verified. Static source inventory does not
establish runtime authority or consumer drain.

| Proposed row | Current authority (ledger) | Target | Notes |
| --- | --- | --- | --- |
| S3-L1 CRM contact | Host `chronicle_crm` entity `crm_contact` | Agency CommercialContact and Organization | Reviewed person-shaped rows target `agency_commercial_contact`; organization-shaped rows target `agency_organization` plus its private commerce component. Neither root is a User or Discovery grant. Split rule is §6 and §10.1. |
| S3-L2 CRM opportunity | Host `chronicle_crm` entity `crm_opportunity` | Agency Opportunity (`agency_opportunity`) | Proposed commercial record. Host originally shipped no public canonical route, JSON:API or GraphQL dump; commercial scalars still ride host `clientProfile` / `clientDeliverables` / `clientInvoices` transport. |
| S3-L3 CRM activity | Host `chronicle_crm` entity `crm_activity` | Agency Activity (`agency_activity`) | Proposed activity log linked to an opportunity. Ontology draft is not revisionable; host revision shape is **unverified** from this checkout (§10.2). |
| S3-L4 Business intake | Host `chronicle_forms` (business policy and outbox) plus `chronicle_service_intake` (routing, mapping, queue/retry) | Agency Intake (`agency_intake_submission` plus intake orchestration) | Generic form validation and provenance stay on the host. Tenant field mappings stay in the host overlay. Vendor JSM (`wl_service_intake.gateway`) stays host. |
| S3-L5 Intake webform submissions | Host Webform submissions used as business intake | Agency IntakeSubmission | Bytes and generic Webform mechanics stay host. Agency owns the business payload, dispatch key and accept/decline/withdrawn states. Recruiting `career_application` copies onto Slice 2 `agency_application`, not IntakeSubmission (§10.6). |
| S3-L6 Slice 1 contact-lookup port | Host `chronicle_agency` CRM contact policy (depends on `chronicle_crm`) | Existing `agency_host.contact_policy` port, later backed by Agency CRM | Observed Discovery already has a replaceable policy. S1 cannot reach authority `removed` while this leftover CRM dependency keeps `chronicle_agency` installed. See §4. |

Out of Slice 3: Discovery relationships (already Agency), workforce
provisioning (Slice 2), engagement/time and client membership (Slice 4),
marketing campaigns (Slice 5), payment rails, and the disabled `wl_*`
twins (legacy namespace retirement).
`crm_client` / `wl_crm_client_profile` are host selection plugins, not
stored entity types; they are not copy sources.

Observed: `agency_staff` already owns invitation-only Discovery.
Discovery commands do not create a CRM contact, opportunity, activity or
intake submission. `createOpportunity` in the ontology draft already
states that Discovery explorers never become commercial contacts through
that action. Slice 3 must keep that wall.

## 2. Target object types and actions

Proposed ontology subset. Draft v0.1.0 machine names are in
`ontology/ontology.yml` after agency#25. They remain draft: a Slice 3 G1
is still required before expand uses them as an implementation contract.
Existing Discovery storage names are observed and must not be reused as
commercial write paths.

| Proposed object | Observed related storage | Slice 3 role |
| --- | --- | --- |
| CommercialContact | Optional private revisioned `agency_commercial_contact` | Person-shaped commercial record, separate from thin Discovery `agency_person`. A verified Person binding is optional; its absence is valid and grants no entitlement. |
| Organization | Optional workforce `agency_organization`, with private `agency_organization_commerce` values | One root UUID and revision lineage. Current selection belongs to the root; stricter commercial properties require their own access check. Source copying and commands remain unqualified. |
| Opportunity | Revisioned `agency_opportunity`; direct access denied | Registered by `agency_commercial`; full source transfer remains unqualified. Lifecycle `open` → `won` / `lost`. |
| Activity | Revisioned `agency_activity`; direct access denied | Registered by `agency_commercial`; full source transfer remains unqualified. Lifecycle `recorded` (cancel is terminal). |
| IntakeSubmission | Revisioned `agency_intake_submission`; direct access denied | Registered by `agency_intake`; full source transfer remains unqualified. Lifecycle `received` → `accepted` / `declined` / `withdrawn`. The ontology draft leaves IntakeSubmission `legacy_sources` empty. Career applications copy onto `agency_application`. Business intake sources remain a proposed addition (§10.6). |

Proposed actions (ontology placeholders; no service in this change):

| Action | Actor | Effect |
| --- | --- | --- |
| `createOpportunity` | Eligible commercial coordinator | Opens an opportunity against an organization. Does not create a Discovery relationship or mint a contact from a Discovery explorer. |
| `closeOpportunity` | Eligible commercial coordinator | Terminal `won` or `lost`. Does not grant client membership, engagement or settlement. |
| `recordActivity` | Eligible commercial coordinator | Records a bounded activity against an opportunity. Summary is confidential plain text. |
| `submitIntake` | Entitled principal or host-adapted public submitter | Creates a received intake submission. Dispatch is idempotent on `dispatch_key`. Does not create an opportunity by itself. |
| Contact-policy read | Discovery identity adapter | `mayContact()` allow/deny only. Never writes CRM. Never selects a principal. |

Proposed reads (host transport, Agency projection after cutover):

- Coordinator read of one contact, opportunity or activity.
- Coordinator list filtered by organization and opportunity state.
- Intake dispatch status by `dispatch_key` (idempotent replay of the
  original receipt).
- Discovery `mayContact` against the CRM-backed policy (§4).

Commercial GraphQL/JSON:API dumps are not proposed. Host presentation
that already projects commercial scalars keeps that transport.

## 3. Separation rule

CRM writes and Discovery entitlements never share a code path and never
grant each other's privileges.

Observed Discovery wall (`docs/DISCOVERY_CONTRACT.md`): CRM, staff,
client, partner, pending and machine credentials do not acquire
Discovery authority through role names. Contact data never selects or
merges a principal.

Slice 3 adds the converse:

- `createOpportunity` / `closeOpportunity` / `recordActivity` /
  `submitIntake` live under a proposed commercial or intake boundary
  (`Drupal\agency_commercial\` / `Drupal\agency_intake\`, names still
  an ontology open question) and must not call `RelationshipCommands`,
  `InvitationCommands`, `RelationshipReads` or write `agency_discovery`
  / `agency_invitation` / `agency_entitlement`.
- Discovery commands must not call commercial or intake interfaces or
  write those types.
- A CRM role never authorizes a Discovery workspace, summary or queue
  row.
- A Discovery entitlement never authorizes CRM create/close, activity
  write or intake accept/decline.
- Looking up a contact for Discovery (`mayContact`, console find) does
  not create, merge or upgrade a CRM contact.
- A Discovery explorer never becomes a commercial contact as a side
  effect of invitation, accept or console lookup.
- Shared Person or Organization rows, when introduced, are links only.
  Authorization is recomputed from the relationship-scoped entitlement
  or commercial permission on every read.

The existing Discovery mutex and outbox remain Discovery's. Commercial
and intake expand need their own transaction boundaries so a CRM write
cannot take the Discovery fence.

## 4. Contact-lookup port (Slice 1 residue)

This is the Slice 1 leftover that keeps `chronicle_agency` from reaching
authority `removed`.

Observed in this package:

- `agency_host.contact_policy` is a replaceable port
  (`ContactPolicyInterface::mayContact()`).
- The default `EmailContactPolicy` permits a well-formed email and
  refuses every other kind. `AgencyIdentityProvider::mayContact()`
  additionally requires `kind=email` before delegating.
- Console lookup (`IdentitySelection::find()`) checks `mayContact()`
  first, then calls the IdP directory (`IdentityLookupInterface::findEmail()`).
  Those are different ports. IdP exact-contact lookup is not CRM.
- Invitation issue and relationship start also call `mayContact()`.
- Delivery audit is a separate replaceable port
  (`agency_host.delivery_audit`) with a database default. It is not
  this contact-lookup port.

Host integration responsibilities to verify before expansion:

- `chronicle_agency` may remain as an installation adapter after enabling
  `agency_host`. Inventory its remaining services and callers in the host.
- The remaining adapter still depends on `chronicle_crm` for contact
  policy. That is why Slice 1 Discovery authority cannot drain to
  `removed` until Slice 3 ports the policy.
- Three empty update hooks and a delivery-audit bridge are also listed
  on that remnant. The audit bridge is out of Slice 3 unless expand
  proves it still calls `chronicle_crm` (§10.5).

Proposed port, so `chronicle_agency` can later be uninstalled:

1. Keep `ContactPolicyInterface` as the only Discovery entry. Do not
   add a second CRM lookup inside `agency_staff`.
2. While CRM authority is `legacy` or `shadow`, a host replacement may
   still resolve `mayContact()` against `chronicle_crm`. Agency CRM
   rows are not used for Discovery authorization in those states.
3. When CRM authority becomes `agency`, the replacement reads Agency
   CommercialContact/Organization contact services (or a host adapter over those
   types). It must not load `chronicle_crm` or `chronicle_agency`.
4. `mayContact()` stays allow/deny. It does not return CRM entities,
   tax identifiers, opportunities or activities. Ambiguous or multiple
   matches fail closed, matching today's console "none" / refused
   shape rather than leaking existence beyond current host behavior.
5. Contact data still never selects a principal. A CRM hit does not
   bind issuer/subject.
6. Slice 1 may move to `removed` only after: this policy no longer
   lives in `chronicle_agency`; leftover S1 callers are gone; the
   delivery-audit bridge does not require that module; and the empty
   update hooks are retired or proven no-op.

This port is a service replacement, not an `agency_migrate` copier.
Copying `crm_contact` does not by itself remove the Discovery
dependency.

## 5. Intake policy and host form mechanics

Ledger S3 split: Agency owns business intake policy, mapping,
orchestration and dispatch. The host keeps generic Webform mechanics,
validation widgets, provenance, authored locale, mail-subject strings
and staff-notification language.

| Concern | Writer after cutover | Stays host |
| --- | --- | --- |
| Business payload and markings | Agency IntakeSubmission | Generic form schema and widgets |
| Dispatch key and outbox | Agency intake orchestration | Transport adapters |
| Accept / decline / withdraw | Agency named actions | Editorial confirmation copy |
| Tenant field map | Host overlay configuration | The map values themselves |
| Vendor JSM gateway | Host `wl_service_intake.gateway` | Agency keeps a vendor-neutral gateway interface only |
| Recruiting application | Slice 2 `agency_application` | Career editorial content stays host |

Rules:

- Dispatch stays idempotent on `dispatch_key`. A cutover or rollback
  must not send a second external request for the same key. Uncertain
  delivery is recorded and retried as the same intent.
- Generic noncommercial forms keep working when CRM/intake service IDs
  are remapped in the transfer table. An unmapped dispatcher ID fails
  closed.
- Intake accept does not create an opportunity, membership or
  Discovery relationship. A later coordinator action may.
- File bytes stay in File Gate when an intake field is a private
  document. Agency stores the File Gate UUID and marking only.

## 6. Data transfer

Lineage, copy and reconciliation tooling belong to `agency_migrate`
([Migration](MIGRATION.md)). Slice 3 specifies what that tool must
preserve. ID-preserving transfer is decided: copy into tenant-neutral
`agency_*` types with the same integer id, UUID, revision ids,
timestamps and revision authorship, plus a lineage map. The five
approval conditions apply per type below.

| Legacy store (plan) | Proposed Agency type | Copier plugin (proposed name) | Marking default until field map exists |
| --- | --- | --- | --- |
| `crm_contact` person-shaped rows | CommercialContact (`agency_commercial_contact`) | `crm_contact_person` | `personal` for contact routes; unmapped field fails the batch |
| `crm_contact` organization-shaped rows | Organization (`agency_organization`) and its private typed commerce component | `crm_contact_organization` | Private by default; only an explicitly reviewed display alias is shareable. Private source labels never become public legal names. |
| `crm_opportunity` | Opportunity (`agency_opportunity`) | `crm_opportunity` | `internal`; amount `financial` if that property is in the approved field map (§10.3) |
| `crm_activity` | Activity (`agency_activity`) | `crm_activity` | `confidential` for summary |
| Business intake Webform submissions | IntakeSubmission (`agency_intake_submission`) | `intake_submission` | `personal` for payload |
| Private file fields on any of the above | File Gate reference | (same copier, file property) | `personal` or `confidential` as mapped |

`crm_contact` is one host type and two Agency types. Copy is not
"move the entity provider." Each row needs a reviewed discriminator
before the batch starts (§10.1). A row that matches both targets, or
neither, fails preflight.

### Identity-preservation conditions per type

Every copier below is proposed. None exists in this package. Host
adapters will supply `EntityCopierBase` subclasses after G1.

| Type | Collision preflight | Reference retargeting | History and access reconciliation | Resumable, idempotent copy | Authority cutover and rollback |
| --- | --- | --- | --- | --- | --- |
| CommercialContact from `crm_contact` | Shared ID and VID occupancy across both commercial root populations and retained source writers; any different identity collision refuses. | Preserve original ID, UUID, revision IDs and discriminated merge edges. Optional verified Person/client bindings remain distinct from the commercial identity. | Exact typed value and revision digests, original author IDs plus verified UUIDs, selected default revision and private access parity. Historical Audit Chain rows stay untouched. | Resume from committed source identity; an exact retry is a no-op. Conflicting histories refuse. | CRM domain flag. Exact inverse through lineage restores source values without creating or deleting Discovery Persons. |
| Organization from `crm_contact` | Same id/UUID/revision collision check on `agency_organization`. Workforce Slice 2 may already have created organization ids; collisions fail closed. | Retarget organization-shaped `crm_contact` references, including opportunity `organization_uuid` after that copy. Selection plugins `crm_client` / `wl_crm_client_profile` are not rows; their config references must be listed and remapped or left host. | Count parity, exact root and private component history, source labels/address/metadata and discriminated references; root access AND stricter commercial access, without personnel or Discovery grants. | Same resume/no-op rules. | Same CRM domain flag. Rollback does not invent a host `crm_contact` kind the discriminator rejected. |
| Opportunity | Collision check on `agency_opportunity` id, UUID and revision id. | Retarget `crm_opportunity` type name, canonical (private) routes, activity `opportunity_uuid`, and any serialized host references. Host `won_client` account-number derivation stays a host Profile rule until Slice 4/membership placement says otherwise. | Count parity; stage/status digest; financial properties only if mapped; activity references resolve both directions. Access: commercial permission, not Discovery entitlement. | Same resume/no-op rules. Stage constraints stay enforced; copy must not bypass required-by-stage rules by writing a later stage without its prerequisites. | Same CRM domain flag. Closing an opportunity after cutover replays to legacy on rollback. |
| Activity | Collision check on `agency_activity` id and UUID. If the host type is revisionable and the ontology draft stays non-revisionable, that mismatch is a G1 blocker (§10.2), not a silent drop of revision ids. | Retarget `crm_activity` type name and opportunity references. | Count parity; summary digest; every activity points at a copied opportunity. | Same resume/no-op rules. | Same CRM domain flag. |
| IntakeSubmission | Collision check on `agency_intake_submission` id, UUID and revision id. `dispatch_key` uniqueness is a second preflight: two source rows with the same key fail closed. | Retarget dispatcher service IDs, queue item class names, and serialized webform submission ids that mean business intake. Generic form ids stay host. | Count parity; payload digest without printing PII; dispatch-key uniqueness; access-decision parity for submit vs coordinate. Outbox age and duplicate-send checks are rehearsal gates. | Resume must not enqueue a second external dispatch for a key already sent. Uncertain receipts retry the same key. | Intake may be its own authority row (§10.4). Rollback replays Agency accept/decline/withdrawn onto legacy without resending a completed dispatch. |

Shared copy rules (observed `agency_migrate` behavior, proposed here as
the Slice 3 contract):

- Agency defines `agency_*` types. Moving a host-named entity provider
  into this package is rejected (provider reassignment).
- Historical Audit Chain events that name a legacy type stay untouched.
  One minimized lineage event per migrated batch links legacy
  references to Agency references.
- Markings travel with data. An unmapped property stops the run before
  any write.
- Synthetic fixtures only. No live contacts, tax identifiers, intake
  payloads or credentials in this repository.

Record the exact table, field, route, service and test inventory in the host
migration record. Verify that inventory against current source and runtime
consumers before expansion; this package does not certify a host installation.

## 7. Authority, shadow-write, reconciliation and rollback

Authority states match the `agency_migrate` register (whether CRM and
intake are one row or two is §10.4):

| State | Agency writes | Agency reads | Legacy writes | Legacy reads |
| --- | --- | --- | --- | --- |
| `legacy` | no | no | yes | yes |
| `shadow` | yes, parallel, never used for authorization | no | yes | yes |
| `agency` | yes | yes | no (fail closed and alert) | read-only overlap |
| `removed` | yes | yes | no | no; lineage remains for audit verification |

A host that keeps its shared allocation namespaces after legacy removal
must explicitly enroll the target owners for `removed`. Enroll only target
writers, keep the existing owner and table maps to preserve reservation
digests, and qualify the host fence for the same state. The source tables
remain fenced and available for history and occupancy checks. The generic
migration authority reader retains its existing refusal in that state.

The host adapter reads this flag. This package ships no default and no
configuration schema for a CRM or intake domain in this change. A later
expand may document the host key; the operator still approves each
transition as a Decision log line.

Shadow-write points for Slice 3:

1. CRM contact create/update after the legacy `crm_contact` row
   commits, split to Person or Organization by the reviewed
   discriminator.
2. `createOpportunity` / `closeOpportunity` after the legacy
   opportunity write.
3. `recordActivity` after the legacy activity write.
4. `submitIntake` and accept/decline/withdraw after the legacy
   submission and dispatch intent commit, or in the same host unit of
   work with a recorded uncertain recovery if dispatch fails.
5. Contact-policy decisions do not shadow-write. Policy is a read of
   whichever CRM side is authoritative (§4).

Reconciliation checks specific to Slice 3 (clean report required before
cutover):

- Count parity: person-shaped contacts, organization-shaped contacts,
  opportunities, activities, intake submissions, File Gate references,
  dispatch keys.
- Per-field digests for marked personal, confidential and financial
  properties.
- Reference integrity: activity → opportunity → organization;
  opportunity → organization; person-contact → person; intake →
  organization when present.
- Access-decision parity: a principal entitled only for Discovery
  cannot read CRM; a CRM coordinator cannot open a Discovery
  workspace; `mayContact` allow/deny matches the frozen host fixtures
  on synthetic addresses.
- Dispatch parity: each `dispatch_key` has one external send or one
  recorded uncertain receipt; no duplicate send across the rehearsal
  window.
- No unexplained drift over the rehearsal window.

Proposed SLOs (not approved by this document): 99.5% monthly API availability, p95
read under 300 ms, outbox age under 150 s, zero unexplained
reconciliation drift, batch restart within 5 minutes.

Rollback:

- Validate rollback permission and current authority before effects. Acquire
  verified source/target writer exclusion and establish a stable replay boundary.
- Replay Agency changes through lineage, including newly created records and
  deletions supported by the domain. Reconcile complete data, history, references
  and access before atomically restoring legacy authority. Keep exclusion through
  commit and persist rejection of writes on the non-authoritative side. A flag
  change or database restore alone is not this rollback procedure.
- Limits: an external intake dispatch already sent is not unsent;
  capture versus send stay distinct. A Discovery person that existed
  before the copy is not deleted. Historical evidence is never
  re-chained. Contact-policy flips with CRM authority, not with a
  second flag.
- Rehearse on a staging clone before any production cutover.
  Production cutover is not authorized by this document.

Slice 1 `removed` is a later Discovery-domain transition. It is
unblocked by §4, not performed by this design.

## 8. Threat-model inputs

A Slice 3 threat model is not in this change. Inputs from this design:

| ID | Abuse case | Boundary | Proposed mitigation |
| --- | --- | --- | --- |
| S3-T1 | Discovery explorer becomes a CRM contact | Contact policy / createOpportunity | Separate types and commands; lookup is allow/deny only; denial tests both directions |
| S3-T2 | CRM role reads a Discovery workspace | Entitlement | Separate permissions; every read recomputes; shared Person is not a grant |
| S3-T3 | Contact policy leaks whether a CRM row exists | mayContact | Fail closed to the existing refused/none shape; no entity payload |
| S3-T4 | Contact data selects a principal | Identity | Exact issuer/subject from the IdP; CRM hit cannot bind |
| S3-T5 | `crm_contact` copied onto the wrong Agency type | Discriminator | Preflight refuse; no silent person/organization swap |
| S3-T6 | Id or VID collision across commercial root populations | Shared allocation and collision preflight | Fail closed; retain source identities; never renumber |
| S3-T7 | Duplicate intake dispatch across cutover or rollback | dispatch_key | Idempotent send; uncertain recovery; rehearsal proof |
| S3-T8 | Unmapped personal, tax or financial field copied | Markings | Unmapped property fails the batch |
| S3-T9 | Shadow Agency CRM used for Discovery mayContact | Authority flag | Policy reads legacy until CRM `agency`; host adapter is the only flag reader |
| S3-T10 | Generic noncommercial form breaks when CRM IDs move | Dispatcher map | Unmapped service ID fails closed; host-stays forms keep host IDs |
| S3-T11 | Cross-tenant CRM or intake read | Tenant | Tenant from the authenticated principal, never from a tool argument |
| S3-T12 | Leaving contact policy in `chronicle_agency` after CRM cutover | S1 residue | §4 drain checklist; S1 `removed` blocked until the port is gone |

Residuals for a later threat-model write-up: host message delivery for
intake, overlay field-map mistakes, and mixed coordinator credentials
(already refused by Discovery eligibility; commercial expand must keep
that adapter).

## 9. Test-parity list

Maintain a class-level test-parity map in the host migration record, including
CRM breadcrumbs and retained generic-form behavior. Removal is blocked by any
unmapped test without a reviewed reason. The table below identifies behavioral
cases and their proposed destination; it is not a host acceptance receipt.

| Legacy scope | Behavioral cases to port | Agency or host-adapter destination |
| --- | --- | --- |
| `chronicle_crm` | Private contact/opportunity/activity access; query filtering; no public canonical dump; stage constraints; email as duplicate hint not identity; breadcrumb; tax-id field permission; unmarked field refused | Commercial actions + migrate reconciliation + Field Guard |
| `chronicle_forms` (business) | Intake policy; outbox dispatch; idempotent dispatch_key; uncertain delivery; remapped dispatcher IDs | Intake actions + host dispatcher adapter |
| `chronicle_forms` (generic) | GraphQL checkbox, mail-subject, authored-locale, staff-notification language | Host-stays |
| `chronicle_service_intake` | Routing, mapping, queue/retry; vendor-neutral gateway | Intake orchestration; JSM gateway stays host |
| `chronicle_agency` contact policy | `mayContact` allow/deny against CRM; Discovery still starts only after policy and IdP subject checks; no CRM write on lookup | `agency_host.contact_policy` replacement + existing DiscoveryHostTest contact-policy cases |
| Host identity / private files | Identity deactivation denies CRM reads; File Gate UUID still authorizes intake/résumé delivery | Existing identity adapter + File Gate, not copied |

Discovery tests in this package remain the Slice 1 suite. Slice 3
design must not change their outcomes. Observed
`DiscoveryHostTest::testContactPolicyFailsClosed` pins the default
email policy only; a CRM-backed replacement needs its own synthetic
fixtures.

## 10. Open operator decisions

These are questions for a later Slice 3 G1. This document does not
record answers and is not that gate.

1. The split requires a complete reviewed, scoped classification crosswalk.
   Person-shaped rows become CommercialContact; Organization-shaped rows reuse
   the workforce root and private commerce component. Missing, conflicting or
   stale rows refuse preflight. Each host must qualify its review source and
   all-writer fence before copying or changing authority.
2. Activity storage is revisioned. Complete source-history and property-map
   qualification remains required before transfer.
3. Approve the opportunity field map, including whether amount/currency
   / forecast enter Agency. The host CRM originally excluded financial
   forecast fields; the ontology draft currently lists `amount` as
   `financial`. An unmapped financial property cannot be invented at
   copy time.
4. Approve that CRM is one row in the `legacy` / `shadow` / `agency` /
   `removed` register, and whether intake is the same row or a second
   domain.
5. Confirm whether the `chronicle_agency` delivery-audit bridge still
   depends on `chronicle_crm`. If it does not, it leaves with Slice 1
   residue rather than this slice.
6. **Resolved by the Slice 2 design
   (the workforce proposal).**
   Career postings and the résumé/application workflow move to Agency
   in Slice 2 under proposed `agency_recruiting`. `career_application`
   copies onto `agency_application`, not `agency_intake_submission`.
   File Gate, Field Guard and Audit Chain carry over on that Slice 2
   path. Host editorial rendering stays host. Close-date extension
   stays a Slice 2 G1 item in
   [Workforce transfer](WORKFORCE_TRANSFER.md), not a Slice 3 decision.
7. Public commercial projections: keep host `clientProfile` /
   `clientDeliverables` / `clientInvoices` transport, or add Agency
   allowlists in this slice.
8. Module ownership is implemented in `agency_commercial`, `agency_intake`
   and the optional contact/Organization capabilities; production authority
   qualification remains independent of module registration.

## Implementation boundary

The package foundations described above are implemented. The remaining transfer
steps and gates in this document remain requirements, not completed behavior.
Installing the package does not register a complete CRM population copier,
replace host callers or transfer business authority.

### Native pipeline reconstruction

`PipelinePreflight` requires Agency Migrate and an enclosing transaction. It
accepts the complete source Opportunity/Activity snapshots, a separately reviewed
contact projection, explicit host/tenant scope, per-type target occupancy and
independently verified document revision ownership. The caller supplies a current
authorization/source guard and must qualify writer exclusion through commit.

The projection retains original revision ordering and source shapes, maps mixed
contact references with explicit kind/ID/UUID, and preserves anonymous revision
authors without inventing UUIDs. Occurrence dates use strict UTC seconds; calendar
and next-action dates retain their source representation. Missing amount, status
and organization identity values remain absent. Unknown native fields, changed
references, occupied identities and lost transactions refuse reconstruction.

`PipelineProjection::inverse()` reconstructs from its supplied native values.
Comparing the untouched preflight projection proves no stored copy. A copier
must supply actual persisted readback and reconcile every revision and dedicated
field row before acceptance. No route, service selection, writer authority or
provider qualification is established by these helpers.

### Native pipeline history copy

Preflight and history reconstruction accept the native identity-preserving
handler or explicitly enrolled `SharedIdentityStorage`, on the exact caller
connection. Both are closed, known implementations; other handlers still
refuse. This compatibility does not select storage handlers, configure shared
allocation spaces or authorize ordinary writes. The installation must qualify
all source/native writers, their current authority and the shared fence.

`PipelineHistory` accepts the qualified projection inside the enclosing copier
transaction. Its complete target population must be empty or exactly match a
prior copy; partial or unrelated target populations refuse. The helper checks
the native entity classes and physical table ownership, plans all shared and
dedicated rows before insertion, and preserves every current and historical
value without normal save hooks. Identical retries do not add another receipt.

Both callbacks are mandatory: the access guard must requalify the complete source,
tenant, actor, writer exclusion and any prior-copy journal; the evidence callback
must record the required durable evidence. Both must throw on denial or failure.
A callback cannot retain a nested transaction or change the transaction boundary.
The helper rolls back its rows and evidence together, including retained child
scopes. Final readback hydrates typed fields from current locked SQL rows, avoiding
a caller's older MySQL snapshot, and requires an exact source inverse.

The enclosing copier still owns retained reconstruction metadata, contact-root
and claims reconciliation, serial qualification, lineage, current authorization
and source exclusion through commit. This helper registers no provider and does
not enable ordinary native writers or change domain authority.

### Native contact population copy

`ContactHistory` accepts a complete preflighted `ContactProjection` inside the
enclosing copier transaction. Person roots, Organization roots, private
`agency_organization_commerce` rows and scoped `agency_contact_source_claim`
rows must be empty or an exact prior copy together; roots without claims,
orphan claims or other partial occupancy refuse before any write. The helper
restores roots through `ContactRootRestorer`, appends commerce through
`OrganizationCommerceHistory`, restores claims through `SourceClaimHistory`,
reconstructs roots and claims from current locked SQL, and requires an exact
source inverse. Exact retries write no population evidence.

Both callbacks are mandatory: the access guard requalifies the complete source,
tenant, actor and writer exclusion; the evidence callback records required
durable evidence for the population write. Retained child scopes or callback
mutation refuse and roll the population back together. `manifests()` builds
`ContactLineageManifest` entries for the reconstructed roots; MigrationRunner
and LineageStore remain the persistence owners. Verified account maps stay
caller-supplied on the projection. This helper registers no provider, enables
no ordinary native writers and does not change CRM authority.

### Retained pipeline lineage

`PipelineLineageManifest` builds one common history manifest per native root.
It retains source/native layout, revision order, empty-item shapes and only the
identity bindings referenced by that root. Business field values are replaced
with empty slots; source revision digests and selected-default metadata use the
existing `LineageStore` format. The enclosing coordinator must persist these
manifests with the copy and qualify their immutable custody before reading them.

Reconstruction hydrates every native field from current locking SQL reads. It
then rebuilds the complete physical row plan and compares base, revision and
dedicated tables, refusing missing, extra, orphaned or inconsistent rows. The
result must reproduce each retained manifest exactly, including revision
digests. A consistent change to both current and historical values still fails
the digest comparison. Neither retained hashes nor identity bindings establish
present authorization.

The separate mandatory read guard requalifies actor, scope, complete lineage and
writer exclusion around queries and detached entity callbacks. The caller owns
the transaction and must roll it back on failure. Source business-field and
revision ordering is preserved; aggregate reference-binding maps are sorted by
provider and numeric ID, so whole-envelope comparisons must normalize that
metadata ordering. These helpers do not register pipeline copiers, persist
lineage themselves, qualify normal writers or complete the CRM transfer.

### Original activity input receipts

`agency_commercial` owns `agency_activity_request`, retaining the opaque
actor-scoped request key, original input fingerprint and activity ID. Install
and update create an empty table. They never guess original inputs from current
activity values. Routine uninstall refuses while receipts remain.

`ActivityReceiptCopy` validates a complete source receipt population against the
preflighted activity default revisions, preserving each original fingerprint.
Missing historical receipts stay missing. Malformed, duplicate, orphaned or
misbound rows refuse. The target must be empty or an exact complete prior copy;
partial or conflicting custody is not repaired implicitly.

The enclosing coordinator supplies current source, actor and writer-exclusion
guards, owns the root transaction, and records durable evidence through the
required callback. The helper rolls back its nested writes on failure and
compares locked rows after callbacks. The coordinator must reconcile the actual
native history and receipt population together and include receipts in its
final integrity check before commit. This storage helper does not enable native
business writers, transfer authority or establish an actor's retry entitlement.

### Remaining commercial custody

`CommercialCustodySchema` defines native account-number reservations and request
subjects, operating cursors and runs, billing instructions and delivery intent,
billing reviews and intake receipts. Update 10005 creates empty stores; it does
not import data, allocate a number, renew a lease or dispatch an instruction.
Removal refuses while any of these stores contains records, including retired
account reservations and completed work.

`CommercialCustodyCopy` accepts the complete eight-table population under a
caller-owned root transaction and mandatory authorization and evidence guards.
It preserves stored values, including instruction and snapshot text bytes,
nullable values and original IDs. The target must be completely empty or match
the complete prior copy. Partial or conflicting populations are refused; retry
does not repair them or create extra evidence. Required-evidence failure rolls
back every insert in the owned child scope. Reconciliation uses current locking
reads and requires the caller to roll back on any failure.

Closed schema and uniqueness checks do not qualify business relationships. The
host must separately qualify the full source population, current actor, referenced
identities, immutable instruction digest and cross-table links, and all-writer
exclusion. It must pin source and target rows through the final commit together
with contact and pipeline histories. Retired reservations must not be discarded
when their original profile no longer exists. Serial allocation positions and
ordinary writer adoption require separate qualification before activation.

The installed account issuance/retry journey verifies faithful reservation and
request copying, required-evidence rollback, exact retry and changed-target
refusal. Install and removal checks cover all eight stores. This is storage
custody evidence, not qualification of every billing or operating workflow.
Billing execution and settlement remain behind the selected payment adapter.

### Shared commercial sequence qualification

Account reservations, operating runs and billing reviews have independent
integer ID streams. Shared allocation must include every source/native table
and its consumed serial position. Before adoption, qualify copied IDs and
rolled-back allocations, current authority refusal, wrong-connection and
missing-root refusal, request retries without new numbers, and required-evidence
rollback. Account registration of pre-existing numbers uses the same allocation
path as new issuance. UUID, request-key and fixed-cursor stores do not acquire
new integer streams. Native business authorization and all-writer exclusion
remain independently required.

`SharedCommercialSequence` is an optional final constructor argument on the
three commercial writers; it registers no service. Trusted composition supplies
a complete table-to-owner/authority-state map per stream and the exact database
connection. The concrete wrapper inserts the business row and reservation in
the same enclosing scope, including the savepoints used during opportunity
conversion. UUID and fence callbacks cannot replace that original scope before
business insertion. Direct allocator callers still require a root transaction.
Retries or updates that allocate no ID still require the host's business writer
authority guard; this sequence helper does not supply that guard.
