# Agency ontology contract

Status: draft v0.2.0. This is the canonical, tenant-neutral model Agency
owns. Later slices implement a subset. YAML `proposed` is not a route,
command, copier or authority transfer. `agency_recruiting` registers
CareerPosting and Application storage; ontology YAML still marks those
types and the recruiting kind as proposed until the status flip.

The machine-readable contract is [`ontology/ontology.yml`](../ontology/ontology.yml).
JSON Schemas in `ontology/` validate object, link, action and Slice 2
transfer-map lists.
[`OntologyContractTest`](../tests/src/Unit/OntologyContractTest.php) checks
those schemas, the markings and permission rules, the genericity rule,
the Slice 2 recruiting kind, the Slice 2 source-to-target map and the
links named by submission criteria.

This document does not replace the implemented Discovery service contract.
Where a fact is already specified for Discovery, that contract wins.

## Implemented versus proposed

| Status | Meaning |
| --- | --- |
| Implemented | Present in current storage and commands. Discovery types live in `agency_staff`. Posting and application storage live in `agency_recruiting`. Campaign storage and launch live in `agency_campaign`. Expense storage and its record, submit, approve, reject and reimbursement-request actions live in `agency_expense`. Agreement storage lives in `agency_agreement` with no write action. YAML status for Campaign and Agreement stays proposed. RosterParticipation and its four actions are implemented in `agency_roster`. Availability and AvailabilityHold, with their four actions, are implemented in `agency_availability`. Credential claims, verification decisions and their five actions are implemented in `agency_credential`. Proposal storage and its five actions are implemented in `agency_proposal`. |
| Proposed | Design for a later slice. Not a route, command, copier or authority transfer. |

Implemented object types are the five internal Discovery records
(`agency_person`, `agency_principal`, `agency_discovery`,
`agency_invitation`, `agency_entitlement`) plus recruiting storage for
`agency_career_posting` and `agency_application`. Campaign storage and
`launchCampaign` live in `agency_campaign`; ontology YAML still marks
Campaign as proposed. Implemented actions are the Discovery commands,
invitation issue/resend/accept/revoke/inspect, and expired-record
removal. Recruiting actions are not shipped. Campaign launch is
registered storage-and-action, not an ontology status flip.

RosterParticipation, its person link and `joinRoster`,
`pauseParticipation`, `resumeParticipation` and `departRoster` are
implemented in `agency_roster` (under workforce). The join criterion reads
Discovery relationships and entitlements; the personnel-arrangement
alternative waits for Arrangement. Transition reason codes use the optional
`agency_roster_transition_reason` taxonomy vocabulary. A later
suspension or revocation of the join entitlement leaves the participation
in place; the roster read flags it `access_suspended`.

Availability and AvailabilityHold, their four links and
`offerAvailability`, `withdrawAvailability`, `placeHold` and
`releaseHold` are implemented in `agency_availability` (under workforce);
see its README. Capacity is measured in hours. A hold reserves a quantity
of it, and a hold beyond the remaining capacity is refused with
`capacity_exceeded`.

Credential and CredentialVerification are implemented in
`agency_credential`, with the credential links and the submit, renew,
verify, reject and expire actions. Credential kind is a taxonomy term
reference to the shipped `agency_credential_kind` vocabulary.

Expense, its five actions and the `expense_assignment` link are
implemented. Expense status is a list field with the six lifecycle
states; only the actions change it. Each action writes a new revision.
`requestReimbursement` queues a payment-engine obligation. Only the
engine's normalized settled outcome sets `reimbursed`, and no Agency
action does. A refused or failed outcome is recorded on the obligation
and the expense stays `reimbursement_requested`. Expense category is a
term reference to the `agency_expense_category` vocabulary, which ships
with no terms.

Arrangement and CorrectionRequest are implemented. `agency_personnel`
registers Arrangement storage and its propose, amend, review and end
actions. The base `agency` module registers CorrectionRequest storage,
`submitCorrection` and the owner-only outcome record that an owning
module's amend action calls; see [Corrections](#corrections).

The four proposal types, their four links and the actions
`recordSolicitation`, `amendSolicitation`, `decideBid`, `draftResponse`
and `submitResponse` are implemented in `agency_proposal`. Requirement
categories and submission channels use the optional
`agency_requirement_category` and `agency_submission_channel` vocabularies.
A submission's time is the time its receipt is recorded; an optional
delivery time from the receipt is stored beside it.

The other Slice 5 types stay proposed in YAML. `agency_campaign` registers
storage and its named action without flipping that status.
`agency_agreement` registers storage with empty ontology
transitions and no action. Draft v0.2.0 records the Slice 5 decisions as
contract only, with no storage or commands:

| Capability | Owner | Types |
| --- | --- | --- |
| Credential | `agency_credential` (under workforce) | Credential claim, append-only CredentialVerification |
| Availability | `agency_availability` (under workforce) | Availability offer and AvailabilityHold (implemented) |
| Roster | `agency_roster` (under workforce) | RosterParticipation (implemented); no Roster container type |
| Expense | `agency_expense` | Expense with submit, approve, reject and reimbursement-request actions (implemented) |
| Proposal | `agency_proposal` | Solicitation, ComplianceRequirement, ProposalResponse, ProposalSubmission |
| Personnel | `agency_personnel` (under workforce) | Arrangement |
| Corrections | `agency` | One generic CorrectionRequest |

Outgoing requests to vendors and partners are deferred; no type is
defined for them. Assignment implements `declineAssignment` and the
`participant_ready_for_assignment` criterion on `acceptAssignment`. An
assignment lists its required credential kinds as references to the
`agency_credential_kind` vocabulary; the workforce readiness query reads
them at acceptance. The choices and their reasons are in
[Slice 5 ontology decisions](S5_OPEN_QUESTIONS.md).
Organization, Membership, ProfileEvidence, StaffInvitation and
StaffOnboard are proposed for slice 2 under `agency_workforce`.
CareerPosting and Application storage is registered in
`agency_recruiting`; ontology YAML still marks those types as proposed.
Opportunity, Activity and IntakeSubmission are
proposed for slice 3. The proposed Slice 3 transfer design is
[CRM transfer](CRM_TRANSFER.md). Engagement, assignment, time and
statement transfer remains incomplete for slice 4. Six native engagement/time types, including issued statements, and their
explicit command service are implemented. [Native time](NATIVE_TIME.md) defines the current adapter and storage
contract. [Time transfer](TIME_TRANSFER.md) records the separate source mapping
and authority qualification still required.
Career applications are Slice 2 Application records, not Slice 3 intake.

## Model

The contract has three catalogs:

- **Object types** hold durable business records. Each type has a stable
  `agency_*` machine name, identifier flags, a lifecycle, marked properties,
  tenant scope and optional `legacy_sources` for lineage.
- **Link types** name a directed association, its cardinality and which side
  owns the reference. A join table is allowed when neither side can own an
  N:M pair.
- **Action types** are the only writes. Each action has an input shape,
  validation rules, a required permission, optional approval, minimized
  evidence, an idempotency key and a deny-first flag.

Identifiers are an integer id, a UUID and, when the type is revisionable, a
revision id. Migration must copy those values. Host-named legacy type ids
are lineage, not Agency type ids.

### Relationship kinds

Relationship is one conceptual type with kinds: discovery, workforce,
recruiting, client, partner and supplier. Discovery is implemented today
as `agency_discovery`. Other kinds have proposed machine names.
Workspace projections emit `kind: discovery` only.

Invitation lifecycle is separate from relationship state. Entitlement
status is separate from both. Application and recruiting labels are not
Discovery states. They use the proposed `recruiting` kind
(`agency_recruiting`) plus the Application and CareerPosting objects.
Those objects have deny-by-default storage; the kind and recruiting
actions remain proposed.

### Markings

Every property has one marking:

| Marking | Use |
| --- | --- |
| public | May appear in an audience projection when that field is allowlisted. |
| internal | Coordinator or operator use. Not a participant field. |
| confidential | Restricted coordinator use. Notes, tokens and raw details. |
| personal | Personally identifying fields. Field Guard applies at write boundaries. |
| financial | Amounts, rates, billable flags and currency. |

An unmapped property blocks migration. Raw `details` blobs are confidential
even when some decoded fields are public.

### Tenant scope

Tenant identity is derived by the host, never from a caller-supplied type
argument. Every object denies cross-tenant reads. Person, principal and
organization rows may be shared within one tenant when more than one
relationship still needs them.

Tenant display names, policy periods, retained-information statements,
fallback contact routes and close reasons are host configuration. They are
not package defaults and are not ontology properties.

### Projections

Reads expose allowlisted projections, not entity objects. Current audiences
are participant workspace, participant summary, coordinator queue and
evidence metadata. Unknown fields are ignored. Evidence metadata is limited
to opaque identifiers, operation, state, waiting side, timestamps and an
actor hash in Discovery. Native time uses the accountable local account ID in
its separate minimized evidence contract. Contacts, notes, tokens, credentials and file data are
forbidden there.

### Actions

A write is a named action. An action may list submission criteria. Each
criterion has an id, a plain statement, the declared links it reads (or
`input`) and a stable denial reason. Criteria are checked before the
write; a failed criterion refuses the action with its denial reason and
writes nothing. Criterion ids are unique within an action. Positive Discovery writes share a transaction
with the required outbox insert. Access-reducing actions
(`withdrawRelationship`, `revokeInvitation`, `suspendAccess`) commit denial
and immutable local intent together before drain. A failed drain never
reopens access. Staff writes use a workforce evidence shape
(relationship id, classification hash). Recruiting writes use a
recruiting evidence shape (posting id, application id). Both keep the
forbidden contact, note, token, credential and file list.

Idempotency keys are one user intent. The published pattern is
`^[A-Za-z0-9_.:-]{8,128}$`. The same key and payload replay the original
minimal receipt while the actor still has authority. A different payload
with the same key is refused. Terminal participant retries are
`not_found`.

Participant actions authorize an entitled exact issuer/subject pair. They
do not use a Drupal permission name. Coordinator actions require the
listed Drupal permission, host eligibility and, except recovery, assignment.

Implemented Slice 5 actions name the exact readable permission string the
owning module defines, such as `coordinate agency roster` or
`review agency expenses`. The roster and availability grants were renamed
from `agency_roster.coordinate` and `agency_availability.coordinate`; a
post-update moves them on existing roles.

## Compatibility

The contract version is semantic. Adding a proposed type is compatible.
Promoting a proposed type to implemented is compatible when the published
shape is unchanged. After the first beta, implemented S1 and S2 types are
frozen. A breaking change needs a deprecation cycle: announce the
replacement, keep the old name readable for one minor, then remove it no
earlier than the next major.

## Open questions for the operator

These are the decisions this draft needs before later slices treat the
model as frozen.

1. Approve `agency_*` entity types with identifier-preserving copy and a
   lineage map, instead of moving host-named providers into this package.
2. Keep Discovery on `agency_discovery` and give other relationship kinds
   their own machine names, or later unify kinds under one type id.
3. Approve the proposed submodule names: `agency_workforce`,
   `agency_recruiting`, `agency_commercial`, `agency_intake`,
   `agency_engagement`, `agency_agreement`, `agency_expense` and
   `agency_campaign`. Posting and application types belong to
   `agency_recruiting`. The submodule now registers those types; YAML
   status, recruiting actions and a `recruiting` authority row do not
   ship in this registration.
4. Approve the marking vocabulary and the rule that an unmapped property
   stops migration.
5. Approve participant authorization as an entitled principal rather than
   a Drupal permission.
6. Approve the draft as ontology v0 for the ontology approval gate, with
   slice-five types remaining proposed until each capability is
   implemented.
   Ontology YAML still marks Slice 2 recruiting types as proposed.
   Storage registration does not close G-ONT.

## What this version does not do

- It does not install modules, create records or change permissions.
- It does not move host adapters or legacy tables.
- It does not define host API paths or a public JSON:API surface.
- It does not authorize a real invitation, cutover or release tag.
- Proposed actions are placeholders for slice design. Their permission
  machine names are not shipped permissions.

## Corrections

A correction request names its target by entity type, UUID and revision.
Only the subject of that target revision may submit one: the acting
principal must be bound, through an active principal binding, to the
person the target revision records. Submitting changes nothing on the
target.

Only the module that provides the target entity type resolves a
correction, from inside its own amend action and transaction. It
implements `Drupal\agency\Correction\CorrectionTargetInterface`, tags
the service `agency.correction_target` and calls
`agency.correction_requests` `recordOutcome()` with its registered
instance. A handler from another module, an unregistered handler, or a
correction cited on a different record is refused. Arrangement is the
first owner: `amendArrangement` applies a correction by writing a new
revision that cites it, or declines it with a reason and writes no
revision. TimeAmendment is unchanged.
