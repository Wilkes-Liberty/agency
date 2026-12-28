# Capability boundaries and delivery plan

Agency remains one Drupal.org project and one Composer package, `drupal/agency`.
Optional submodules provide independent installation boundaries. Existing names,
entity types and service identifiers remain owned by their current modules until
an explicit compatible upgrade transfers them. No new capability is enabled by
this plan or by installing the base module.

## Inventory and implementation status

| Module | Intended responsibility | Current status |
| --- | --- | --- |
| `agency` | Shared tenant-neutral configuration | Existing foundation |
| `agency_staff` | Discovery relationships and workspace | Existing implementation; configured host required |
| `agency_workforce` | Invitation recovery, workforce reads, readiness and assignment coordination | Existing adapters; broader workflows remain planned |
| `agency_organization` | Shared organization identity | Native storage registered; authority qualification remains separate |
| `agency_commercial` | Commercial records, commands and payment instruction orchestration | Existing implementations; CRM preservation and authority work continues |
| `agency_commercial_contacts` | Private person-shaped commercial contact history | Native storage registered; authority qualification remains separate |
| `agency_recruiting` | Career postings, applications and candidate progression | Storage registered; full recruiting workflow remains incomplete |
| `agency_engagement` | Engagement, client membership, time records, statement snapshots and invoice draft rules | Existing implementations; migration and authority work continues |
| `agency_expense` | Expense submission, review and reimbursement obligations | Storage, record, submit, approve, reject and reimbursement request implemented; payment-engine adapter is host wiring |
| `agency_agreement` | Agreements, changes, renewals and termination | Storage registered; named write actions remain planned |
| `agency_campaign` | Campaign planning and launch | Storage and launchCampaign implemented; channel adapters remain planned |
| `agency_intake` | Qualified inquiries and durable delivery | Existing implementation; host delivery adapter required |
| `agency_host` | Discovery identity, transport, console and custody | Existing implementation; host configuration required |
| `agency_migrate` | Preservation, lineage, reconciliation and authority transfer | Existing framework; each source mapping requires qualification |
| `agency_proposal` | RFP, RFI, RFQ and related response workflows; outgoing vendor/partner requests | Solicitation, requirement, response and submission storage with five actions; outgoing requests deferred |
| `agency_api` | Versioned business-command endpoints and authorized JSON projections. | Hidden experimental scaffold; no domain implementation |
| `agency_mcp` | Governed agent tools grouped by the installed business capabilities. | Hidden experimental scaffold; no domain implementation |
| `agency_crm` | Relationship and sales workflows over existing commercial records. | Hidden experimental scaffold; no domain implementation |
| `agency_billing` | Merchant invoice creation, review, issuance, corrections and obligation tracking. | Hidden experimental scaffold; no domain implementation |
| `agency_time` | Time-entry and statement workflow presentation over the existing time owner. | Hidden experimental scaffold; no domain implementation |
| `agency_personnel` | Confidential employment and contractor administration, personnel records and offboarding. | Effective-dated arrangement storage with propose, amend, review and end actions and correction outcomes; offboarding not implemented |
| `agency_credential` | Credential evidence, verification source, scope, validity and renewal workflow. | Claim and append-only verification storage with submit, renew, verify, reject and expire actions; workforce readiness reads it at assignment acceptance |
| `agency_availability` | Offered capacity, timezone, freshness, tentative holds and conflicts with accepted commitments. | Offer and hold storage, the four ontology actions, holds that reserve hours of capacity and a coordinator capacity read; conflicts with accepted assignments are not yet projected |
| `agency_roster` | Continuing approved participation, pause, return and departure between engagements. | Participation storage with join, pause, resume and depart actions and an active roster read |
| `agency_portal` | Audience-specific participant and client workspace composition. | Hidden experimental scaffold; no domain implementation |
| `agency_jsonapi` | Explicitly reviewed entity resources for clients that need JSON:API. | Hidden experimental scaffold; no domain implementation |
| `agency_graphql` | Optional typed projections over authorized Agency domain reads. | Hidden experimental scaffold; no domain implementation |
| `agency_triage` | Read-only Jira Service Management support-queue view for coordinators. | Slice 1 implemented: one workspace-keyed queue, Drupal GET proxy, React island. Security queue, drafts and webhooks remain later |

Scaffolds contain metadata and a scope document only. They are deliberately hidden
and experimental. They install no schema, routes, permissions, tools, configuration
or authority adapters. A directory or installed scaffold is not readiness evidence.
Credential, availability and roster are implemented as optional submodules under
workforce. Ontology ownership and record contracts are in
[Slice 5 ontology decisions](S5_OPEN_QUESTIONS.md); schemas and authoritative source
mappings arrive with each implementation.

## Independent components

| Component | Integration obligation | Evidence before claiming support |
| --- | --- | --- |
| File Gate | Protected résumés, personnel evidence, agreements, expense receipts and financial documents use authorized file delivery; retain references and provenance. Scan and claim handling remain explicit host/provider responsibilities. | Unauthorized, stale, revoked and cross-tenant downloads refused; protected bytes absent from public paths, caches, API/MCP output and logs. |
| Field Guard | Apply field policy alongside entity and action access in every audience projection, query, serialization, write, export and tool. Reuse its explicit-permission primitive. | Restricted field read/write, expansion, cache and export denial; same grants across UI/API/MCP; no role inheritance bypass. |
| Audit Chain | Reuse Agency's durable transactional outboxes and the public keyed logger. Minimize events and preserve actor, correlation, causation and deduplication references. | Required local evidence failure rolls back positive actions; retries do not duplicate events; failed delivery never reopens revoked access; local persistence and chain delivery are reported separately. |
| Identity and Sentinel | Identity providers authenticate; domain policy authorizes; Sentinel governs tools. Discovery, employment and access remain separate. | Actor, audience, tenant, current grants and revocation verified at the business boundary. |
| Payment engine | Agency owns invoices and obligations; Moneta or another adapter executes payments and reports normalized outcomes. | Invoice lifecycle works without Moneta; callbacks are verified, replay-safe and cannot turn initiated payments into settled ones. |

These obligations cover existing and future modules. Existing implementations have
bounded proofs documented in their own guides; this plan does not upgrade those
proofs into whole-product qualification. A capability declares direct dependencies
when it implements those contracts. Do not force every installing agency to enable
all transports, private document handling or a particular payment engine.

## Domain-specific integration scope

| Domain | Protected files | Restricted fields | Required evidence |
| --- | --- | --- | --- |
| Staff, workforce, personnel, credentials and roster | Personnel and verification documents | Private relationship, employment, readiness and identity details | Invitation, consent, review, credential decision, participation and access changes |
| Recruiting | Résumés and application attachments | Candidate information, reviewer notes and decisions | Submission, withdrawal, decision and authorized evidence access |
| CRM, commercial and intake | Authorized supporting documents | Contacts, claim history, confidential client information | Relationship changes, merges, inquiry acceptance and dispatch outcomes |
| Engagement, time, billing and expense | Statements, invoices and receipts | Rates, amounts, private time and financial details | Submission, approval, acceptance, issuance, correction, dispute and settlement outcome |
| Proposal | Solicitations, amendments, partner evidence and response artifacts | Bid pricing, evaluator notes and partner-specific information | Bid decisions, approvals, amendment acknowledgements, submission receipts and award/loss outcomes |
| Agreement and campaign | Signed agreements and campaign artifacts where protected | Terms, signatures, audience and relationship data | Agreement lifecycle, campaign launch and delivery outcomes |
| Portal, API, JSON:API, GraphQL and MCP | Reference the domain's protected delivery path | Preserve the domain's entity and field policy through every representation | Call the same domain commands; retain initiating actor and correlation rather than creating parallel business events |
| Host and migration | Preserve protected-file references and historical evidence | Preserve access semantics through overlap and rollback | Existing custody, copy, authority, rollback and durable evidence contracts |

## Cross-domain work that must not disappear

- **Readiness:** workforce composes credential, agreement and assignment requirements;
  a verified credential is never an automatic access grant.
- **Capacity:** availability offers, tentative holds and accepted engagement assignments
  remain separate; timezone and freshness are explicit.
- **Renewals and offboarding:** agreement renewals, credential expiry, personnel departure
  and roster pause/return have named owners and preserve outstanding obligations.
- **Disputes:** engagement owns outcome disputes; billing owns invoice/payment disputes;
  personnel owns correction and employment-record workflows within applicable policy.
- **Notifications:** domains own next-action intent; replaceable channel adapters own
  delivery. Preferences, retry, opt-out and secure fallback are explicit. Delivery is
  not proof of acceptance or signature.
- **Reporting:** authorized shared queries and aggregate projections, not a parallel
  database or a worker-surveillance score. Record waiting time on the agency as well
  as participant tasks.
- **Accessibility and localization:** participant journeys support correction, help,
  understandable state, keyboard access and translated interface text.

## Sequence and acceptance

1. Complete the current extraction's preservation, caller adoption and qualification.
   Scaffolding does not close migration or runtime-authority gates.
2. Scope one complete journey per capability: actor, outcome, current owner, state model,
   tenant and audience rules, provider contract, command/query shape, failure and recovery.
3. Implement the smallest useful domain slice and its relevant File Gate, Field Guard
   and Audit Chain integrations. Reuse current services before introducing new ones.
4. Add JSON commands and projections, then optional MCP, JSON:API or GraphQL adapters
   where a real client needs them. Never expose generic writes around domain commands.
5. Qualify independent installation, upgrade, denial, replay and recovery. Remove the
   scaffold label and hidden flag only when the advertised slice works. Release notes
   distinguish available behavior from the remaining product direction.

Package-wide scaffolding is tracked in [3643448](https://www.drupal.org/project/agency/issues/3643448).
Existing public records remain canonical for their domains:
[workforce/recruiting](https://www.drupal.org/project/agency/issues/3637792),
[commercial](https://www.drupal.org/project/agency/issues/3637787),
[engagement/time](https://www.drupal.org/project/agency/issues/3637791),
[intake](https://www.drupal.org/project/agency/issues/3637793) and
[audience profiles](https://www.drupal.org/project/agency/issues/3637786).
New behavior outside those records needs a deduplicated public issue before its
implementation. No new feature is marked delivered by this packaging increment.

## Namespace status

The module names above are assigned within this package. They are not separate
reserved Drupal.org project names. The existing `agency` project remains the public
home. Creating empty projects solely to hold names is contrary to Drupal.org's
[namespace policy](https://www.drupal.org/docs/develop/managing-a-drupalorg-theme-module-or-distribution-project/maintainership/offering-to-become-a-project-owner-maintainer-or-co-maintainer/how-to-become-project-owner-maintainer-or-co).
A future independent project needs a real maintenance/release boundary and a checked
namespace; splitting projects is not necessary to enable modules independently.
