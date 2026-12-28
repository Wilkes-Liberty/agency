# Agency

Agency is a Drupal package connecting people, clients, agreements, delivery and
payment across the life of a working relationship. Its product journeys are
Win, Staff, Prove and Settle; those journeys do not prescribe module boundaries.

This is an early package foundation, not a complete agency application. See the
[working North Star](docs/NORTH_STAR.md) for the intended experience, including
integration with the tools people already use.

The base module owns shared, tenant-neutral configuration. Capability modules
own their business records and workflows. General CMS concerns remain with the
host site, while identity, protected-file delivery, evidence, and payment
engines remain independent dependencies.

## Capability plan

The [capability inventory](docs/CAPABILITY_PLAN.md) distinguishes existing behavior
from hidden experimental scaffolds for API, MCP, CRM, billing, time, portal,
JSON:API and GraphQL. Proposals, personnel, credentials, availability and
roster are implemented. All modules ship in this one project. Scaffolds do not
register endpoints or business records. Existing module identifiers and
storage owners are preserved.

## Modules

- `agency` provides the shared package foundation and tenant configuration.
- `agency_staff` is the capability boundary for workforce relationships and the
  Discovery workspace.
- `agency_workforce` provides staff invitation issuance, acceptance and recovery,
  and an audited own-profile read through explicitly configured host adapters.
- `agency_recruiting` registers career posting and application storage. Enabling
  it copies no host data and transfers no recruiting authority.
- `agency_campaign` registers marketing campaign storage and the launch
  action. Enabling it creates no campaigns and grants no relationship or
  roster authority.
- `agency_expense` registers expense storage and the record, submit,
  review and reimbursement-request actions. Enabling it creates no
  expenses and grants no assignment, engagement or roster authority.
- `agency_agreement` registers agreement storage. Enabling it creates no
  agreements and grants no engagement or roster authority. Ontology
  transitions remain empty; this registration does not invent a write
  action.
- `agency_triage` mounts a read-only support-desk queue for coordinators.
  Enabling it writes nothing to Jira and does not open the Security queue.
- `agency_migrate` copies host records into Agency types with lineage, shadow
  reconciliation and operational authority. Host adapters supply copier plugins
  and verified writer exclusion. Qualified nonempty rollback is available for
  reviewed equal-layout copiers under a verified writer fence.

`agency_staff` provides invitation-only Discovery domain services, internal
entity storage, scoped workspace/summary projections and a durable evidence
outbox. See the [provisional service contract](docs/DISCOVERY_CONTRACT.md).
The host supplies authentication, transport and the participant interface.
The default identity adapter denies access. Enabling the module creates no
relationships, accounts, roles or invitations, and sends no notifications.

`agency_workforce` preserves anonymous staff onboarding separately from Discovery.
Its optional services commit local account/profile provisioning, invitation
consumption and evidence intent together. The host supplies storage, policy,
provisioning and writer-boundary adapters; all four default to refusal. Enabling
the module supplies no public route, sends no mail and transfers no authority.
See the [invitation adapter guide](modules/agency_workforce/README.md).
Routine uninstall preserves populated migration and invitation recovery stores,
and the Slice 5 roster, availability, credential, expense, personnel, proposal
and correction records; retiring an installation requires a reviewed retention
and recovery procedure. An empty install still uninstalls.

`agency_recruiting` stores `agency_career_posting` and `agency_application`
records. Entity access is denied by default. There are no routes, forms, Views
or menu links. A published open posting requires a future close deadline. An
application may omit a posting. Résumé bytes stay in File Gate; the row stores a
File Gate UUID. See the [recruiting module note](modules/agency_recruiting/README.md).

`agency_campaign` stores `agency_campaign` records. Entity access is denied
by default. `launchCampaign` creates a draft or activates an owned draft
after an explicit coordinator grant. Required evidence shares the write
transaction. See the [campaign module note](modules/agency_campaign/README.md).

`agency_expense` stores `agency_expense` records. Entity access is denied
by default. Principals with the record grant record and submit their own
expenses on an active assignment. Reviewers with the review grant approve,
reject and request reimbursement for engagements they review, never their
own. Only the payment engine's outcome marks an expense reimbursed.
Amounts stay off the evidence metadata. See the
[expense module note](modules/agency_expense/README.md).

`agency_agreement` stores `agency_agreement` records. Entity access is
denied by default. There is no named write action yet. See the
[agreement module note](modules/agency_agreement/README.md).
Credential, availability and roster are implemented as optional submodules
under workforce: `agency_credential`, `agency_availability` and
`agency_roster`. Personnel arrangements and proposals are implemented in
`agency_personnel` and `agency_proposal`. Each stores its records with the
Entity API, writes only through its named actions and is disabled until a
site enables it. See [Slice 5 ontology decisions](docs/S5_OPEN_QUESTIONS.md).

The alpha7 migration scope adds a value-based post-cutover writer with a durable
operation journal, ordered replay for reviewed equal-layout copiers, and
rollback that reconciles the whole domain and commits the authority handover
with its receipts in one transaction. Backup restoration requests are refused.
Stored map fields keep their exact values through capture, copy, merge and
overwrite; unsupported map layouts and writes outside the writer's transaction
connection are refused. Read-only preflights qualify contact, issued statement,
personnel evidence file and signed-document histories without writing.

The host supplies the reviewed copier compatibility and the writer fence. This
release does not qualify a production cutover. Commercial and intake storage
is registered, while the default container services remain refusing
implementations. Engagement and time have empty private native providers with a refusing default
authority adapter. Their mapped compatibility helpers still operate over explicitly
supplied host storage; native registration transfers no source authority.
Coordinators can set revisioned commercial terms on native engagements. New
entries use the engagement's billable default unless they supply an explicit
value. Completed timers use the current default. Closing an engagement to new
time blocks new entries and timers while preserving corrections and completion
of open timers.
Explicitly constructed writers can operate through reviewed storage and policy
adapters; see the
[commercial module](modules/agency_commercial/README.md),
[intake module](modules/agency_intake/README.md) and
[transfer status](docs/CRM_TRANSFER.md). These foundations do not establish
completed workforce, CRM, intake or time extraction.

## Host contract (`agency_host`)

`agency_host` is the generic host adapter: identity history, private Discovery
transport, coordinator console, invitation custody, evidence maintenance and
`drush agency:readiness`. It replaces the default denying identity service.
Tenant values stay in the installing site; this module ships empty defaults.

The host supplies:

- PHP settings `agency_host_identity` (issuer, binding version/mode, and IdP
  Admin API connection). Former `chronicle_agency_*` setting names remain
  readable during adoption.
- Config `agency_host.settings` for the BFF consumer, covered authmap
  providers, contained OpenID Connect clients, coordinator role denylist,
  protected account names, clean-origin source modules, and extra containment
  scans.
- Config `agency_host.identity_tokens` for the dedicated participant issuer and
  audience. Historical `paladin_issuer` / `paladin_audience` keys remain so
  already-qualified binding fingerprints do not change.
  `jwks_forced_refresh_interval` is the minimum seconds between forced JWKS
  refetches for an unknown `kid` (default 60). Binding fingerprints do not
  include this interval.
- Invitation custody in `$settings['agency_host_invitation_delivery']` (not
  config). The AES associated data stays `agency-delivery:1:`.
- Optional plugins: replace `agency_host.contact_policy` for CRM resolution,
  and `agency_host.delivery_audit` when a site-specific audit recorder exists.

Qualified binding fingerprints keep HMAC `chronicle-agency-history-key-v1` and
the digest schema slot keyed `chronicle_agency`. Do not add `agency_host` to
that array. Enabling `agency_host` copies former `chronicle_agency` tables,
config, state, key/value collections and queue items; it never drops the
source, so a code rollback can still read custody. Uninstall
`chronicle_agency` only after `agency_host` is enabled and copies succeed.
Clean-origin qualification stays pinned to schema 10003. `agency:origin-plan`
loads the configuration objects it compares before opening its read-only
PostgreSQL snapshot, so a cold `cache_config` bin after cache rebuild does not
refuse the first plan. The reviewed
Externalauth writer reference is `2.0.15`. Writer bytes match 2.0.13 and
2.0.14; the digest changes because the version string is part of it. See the
[2.0.15 review](docs/EXTERNALAUTH_2.0.15.md). The reviewed OpenID Connect
writer reference is `3.0.0-alpha11`; see the
[alpha11 review](docs/OPENID_CONNECT_3.0.0-alpha11.md).

## Configuration boundary

The host must provide `agency.settings`. No agency name or policy period ships
as a package default. The schema declares these keys:

- `display_name`
- `policy.invitation_validity`
- `policy.acknowledgement_period`
- `policy.follow_up_period`
- `policy.retention_after_close`
- `policy.summary_window` (optional, enables expiring terminal summaries)
- `policy.retained_information_statement`
- `policy.fallback_contact_route`: explicit `{kind, value}` contact mapping;
  legacy plain-text values must be replaced without inferring the channel.
- `policy.close_reasons`

Drupal's status report returns an error while `display_name` is absent or blank.
Invitation and participant-workspace code must call
`agency_require_display_name()` and refuse to operate in that state.
Policy values and participant-facing close wording belong to the installing
agency and must be configured before any real invitation is prepared.
Period values use a supported ISO 8601 subset: whole-number components, with
optional fractional seconds. Use `P7D`, `PT12H`, `PT1H30M` or `PT0.5S`; express
fractional days or hours using smaller whole units. Week values stand alone
(`P2W`), without other components. The retained-information statement is
tenant-authored text. The fallback contact route is an explicit `{kind, value}`
mapping; replace a legacy plain-text value without inferring the channel.
Discovery rejects zero durations. Calendar years/months clamp to the last day
of the target month in UTC before adding the remaining days/time. Summary
expiry is independent of record retention.

The restricted [retention services](docs/DISCOVERY_RETENTION.md) report when
closed and withdrawn records become due, then remove one reviewed expired
context and its revisions. Retention starts at each record's stored terminal
time. Current policy supplies the period; a later change moves outstanding
deadlines without rewriting that timestamp. Shared person and identity records
remain when other relationships still need them. Automatic scheduling, message
custody and backup restoration stay with the host. A preview is not evidence of
deletion. Summary-link expiry and message-payload expiry are separate from
relationship retention.

## Storage and dependencies

Agency stores business data through Drupal's Entity API in the host Drupal
database, with an `agency_*` logical boundary. It does not require a separate
database. Audit Chain is a package dependency; Agency records business actions
through its public contract rather than copying its implementation. Field Guard
provides the explicit-permission check used at coordinator authorization
boundaries; Agency does not reproduce that access primitive.

### Database support

| Database | Supported for |
| --- | --- |
| MySQL 8.0 | Everything |
| MariaDB 10.11 | Everything |
| PostgreSQL 16 | Everything |
| SQLite | Contact phone storage only |

Migration authority and commercial contact source claims need row locks.
SQLite cannot provide them, so Agency Migrate and Agency Commercial Contacts
refuse to install on SQLite and report an error on the status report. CI runs
the full test suite on MySQL 8.0 and PostgreSQL 16 with Drupal 11.4 and 11.5,
and on MariaDB 10.11 with Drupal 11.4.
See [database requirements and test coverage](docs/DEVELOPMENT.md#database-requirements-and-test-coverage)
before choosing a database.

## Supported versions

- PHP 8.3 or later
- Drupal 11.4 or later. Drupal 12 is not supported yet.

CI tests Drupal 11.4 on PHP 8.3 and Drupal 11.5 on PHP 8.4. A separate,
non-required check analyses the code against the Drupal 11.x development
branch and fails when shipped code calls a deprecated core API. Actual passing
results, not the presence of a workflow, establish compatibility.

## Installation

Require the package with Composer, then enable only the modules you need:

```sh
composer require drupal/agency
drush pm:install agency_staff
```

Composer installs Audit Chain and Field Guard with the package. Some
submodules need further projects. Composer lists them as suggestions; require
them before enabling the module.

| Module | Also require | Notes |
| --- | --- | --- |
| `agency`, `agency_staff`, `agency_workforce` and its submodules, `agency_recruiting`, `agency_campaign`, `agency_expense`, `agency_agreement`, `agency_proposal`, `agency_engagement`, `agency_intake`, `agency_migrate`, `agency_triage` | Nothing further | `agency_migrate` needs MySQL, MariaDB or PostgreSQL; see [Database support](#database-support). `agency_triage` needs a host-supplied Jira credential; see the [triage module note](modules/agency_triage/README.md). |
| `agency_commercial` | Nothing further | Contact phone input checks use `giggsey/libphonenumber-for-php` 9, installed with Telephone 2. Inquiry drafts read Webform submissions when `drupal/webform` 6.3 is present. |
| `agency_commercial_contacts` | `drupal/telephone:^2.0`, `drupal/address:^2.0` | Also enables `agency_organization` and `agency_migrate`. |
| `agency_contact_phone_review` | As `agency_commercial_contacts` | |
| `agency_host` | `drupal/consumers:^1.24`, `drupal/externalauth:2.0.15`, `drupal/openid_connect:3.0.0-alpha11`, `drupal/simple_oauth:^6.1`, `firebase/php-jwt` | `drupal/smtp:^1.4` is optional for private invitation delivery. The Externalauth and OpenID Connect versions are the reviewed identity writers. |
| `agency_api`, `agency_mcp`, `agency_crm`, `agency_billing`, `agency_time`, `agency_portal`, `agency_jsonapi`, `agency_graphql` | Nothing | Hidden experimental scaffolds. They provide no features. |

For example, to enable commercial contacts:

```sh
composer require drupal/telephone:^2.0 drupal/address:^2.0
drush pm:install agency_commercial_contacts
```

Release archives include `tests/` and the ontology fixtures, so an
installed copy can run the module's own tests on a qualification host.
Repository tooling such as CI configuration and changelog fragments is left
out.

## Development and contribution

- [Contributing](CONTRIBUTING.md): issue routing, focused changes and review.
- [Development](docs/DEVELOPMENT.md): Composer, standards and installed-host tests.
- [Architecture](docs/ARCHITECTURE.md): domain, host, integration and evidence boundaries.
- [Ontology](docs/ONTOLOGY.md): draft tenant-neutral object, link and action contract.
- [Migration](docs/MIGRATION.md): identity-preserving copy, reconciliation and rollback.
- [Workforce transfer](docs/WORKFORCE_TRANSFER.md): Slice 2 design; posting and application storage is registered, copiers and recruiting authority are not.
- [Staff onboarding compatibility](docs/WORKFORCE_INVITATION_CONTRACT.md): anonymous invitation, transaction and migration requirements; implementation and host qualification remain separate.
- [Test port](docs/TEST_PORT.md): generic proofs copied from the host scan; tenant values stay on the host.
- [CRM transfer](docs/CRM_TRANSFER.md): proposed Slice 3 CRM, intake and contact-lookup design.
- [Time transfer](docs/TIME_TRANSFER.md): accepted Slice 4 design, native time storage and remaining migration qualification.
- [Maintaining](docs/MAINTAINING.md): development line, remotes and release verification.
- [Security](SECURITY.md): private vulnerability reporting and coverage status.

Module bugs and feature requests belong in the
[Drupal.org issue queue](https://www.drupal.org/project/issues/agency).

## Maintainers

- [Jeremy Michael Cerda](https://www.drupal.org/u/jmcerda) — <jmcerda@wilkesliberty.com>
- Wilkes & Liberty, LLC — [wilkesliberty.com](https://wilkesliberty.com)

Completed recommendations can use the explicit [operating review store](docs/OPERATING_RUN_REVIEWS.md). Review dispositions do not approve business actions.

The [durable scheduler](docs/OPERATING_RUN_SCHEDULER.md) advances an installed queue and its cursor atomically, sharing seat locks with claim workers.

The [commercial hygiene review](docs/COMMERCIAL_HYGIENE.md) provides bounded, resumable counts through explicit storage, lock and authorization adapters.

[Commercial tool sessions](docs/COMMERCIAL_TOOL_SESSION.md) bind finite requests and disclosures to current credentials, explicit transactions and required evidence.

Mapped commercial search adapters can use the [bounded private search owner](docs/PRIVATE_RECORD_SEARCH.md).

Commercial tool adapters use [scoped record queries](docs/TOOL_RECORD_QUERIES.md) for listings and private checklist lookup.
