# Changelog

All notable changes to Agency are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0-alpha39] - 2026-12-29

### Added
- Added a read-only support triage dashboard (`agency_triage`) that shows one
  workspace-keyed Jira Service Management queue on `/admin/agency/triage`.

### Changed
- Removed duplicate checks from GitHub Actions. Drupal.org runs the shared Drupal checks.

### Fixed
- Drupal.org CI no longer stops in the Composer jobs on an unset template variable (#3648858).
- Install the optional host dependencies for tests of the full application.
  GitHub CI and Drupal.org CI also install patched host libraries when Composer
  refuses the versions pinned by Drupal core-recommended.
- Phone storage CI installs patched masterminds/html5 2.14.0 under Drupal
  core-recommended 11.4, without ignoring Composer security advisories.

### Security
- Agency Triage request and SLA reads now return 404 for an issue that the
  configured support queue does not list. A failed queue read also refuses the
  issue.

## [1.0.0-alpha38] - 2026-12-23

### Added
- Contributors can read daily and weekly time entries with owner checks and a continuation indicator.

## [1.0.0-alpha37] - 2026-12-23

### Added
- Operators can qualify a replacement rollback provider in shadow after a verified return, preserving the earlier generation's binding and receipts.

## [1.0.0-alpha36] - 2026-12-23

### Added
- Hosts can enable a read-only My time page for contributors to check their assigned engagements, recorded durations and entry status.
- Contributors can start and stop timers on My time when the site enables reversible timer commands.

## [1.0.0-alpha35] - 2026-12-22

### Added
- Agency Migrate and Agency Commercial Contacts now report unsupported database
  drivers during Drupal installation checks and on the status report. Drupal.org
  issue #3648695.
- For #3648861 career postings have a `deadline_required` policy. Existing and new postings require a deadline by default. A posting with the policy turned off can be published without a close date and accepts role-bound applications until it is closed, paused or filled. A deadline that is present is still enforced. Run database updates to add the field (`agency_recruiting_update_11001`).

### Changed
- Commercial Contacts requires Telephone 2. Existing single-column contact phone fields need a PostgreSQL upgrade before use. Host applications must migrate their own fields and dependencies. Drupal.org issue #3637787.
- For #3637792 the recruiting submission policy now requires a current open posting and a future deadline when a posting UUID is supplied. General applications remain available. The closure policy checks the reviewed revision before a host saves the change.
- Use the Drupal entity API for revision promotion and remove the obsolete Drupal 10 field-table workaround.
- Issue #3648688: Contact phone storage converts to Telephone 2 on every supported database. MySQL, MariaDB and SQLite rename the stored column in place and resume if interrupted; PostgreSQL still converts in one transaction. Stored phone values are never rewritten. Update 10006 fills the normalized E.164 number of each contact's current revision in batches, when the stored value can be read, and records each derived number so history projection still matches the source. Behavior change: native contact writes now accept any common phone format, read in the configurable phone region (default: the site's country, then the United States), and refuse only new or changed input that cannot be read as a phone number. An edit that leaves a stored phone unchanged is never refused. Transfers keep values exactly as received. The report and its status count require permission and an explicit tenant review grant, including for user 1. The upgrade checks the migrated settings before retiring the old validator. The new optional Agency Contact Phone Review module adds a restricted report, Reports > Agency contact phones needing review (`/admin/reports/agency-contact-phones`). It lists each one with its stored value, tenant and UUID, and says how to fix it: re-enter the number through the site's contact editing, which saves through the contact update command and stores the normalized form. Phone region and input checking are configuration (`agency_commercial.phone`), editable at Configuration > Regional and language > Agency contact phones with that module. The record modules still have no routes or forms. CI now runs the phone storage tests on SQLite and MariaDB as well as MySQL and PostgreSQL. The stale `telephone_validation` module entry is removed automatically once Telephone's settings migration has run and every guard holds, and update.php is no longer blocked by it alone.
- Issue #3648856: Contact phone review works without custom code. Commercial Contacts ships a default `agency_commercial_contacts.phone_review_grant` that grants the installation tenant to accounts with `review agency contact phones`, and nothing when the tenant is ambiguous. Behavior change: the status report now shows counts to anyone who can see it, without values or identifiers, and explains why when no tenant resolves instead of omitting the row. Phones that can be read but have no E.164 number are counted separately from phones that cannot be read. A queued cron sweep derives those numbers in bounded batches with the update 10006 ledger, and `drush agency:contact-phones:derive` and `drush agency:contact-phones:report` do the same from the command line. Update 11001 indexes contacts on tenant and normalized phone. The review report adds a caption, the total, a status column, edit links when the site provides them and links to the CSV and JSON exports, and drops the tenant column.
- Finish the Drupal 11.4 floor raise. Agency modules share one transaction
  boundary, `Drupal\agency\Storage\TransactionBoundary`, instead of module
  copies. Core-version branches for retired cores and annotations duplicated by
  attributes are removed. The unused per-module committer services
  (`agency_proposal.committer`, `agency_campaign.committer`,
  `agency_expense.committer`, `agency_roster.committer` and
  `agency_credential.committer`) are removed; `agency_workforce.committer`
  remains replaceable. Composer now suggests the projects that submodules need,
  the README documents per-module installation, and release archives leave out
  repository tooling. CI refuses new retired-core support claims, analyses
  `agency_host` with a PHPStan baseline and checks deprecated API use against the
  Drupal 11.x development branch. Drupal.org issue #3648858.
- The credential replay test now retries the original claim across a clock change (#342).
  The proposal delivery test now checks the one-second deadline boundary with a fixed clock.

  For #3637792, preserve requisitions and compensation across career posting
  revisions. Run database updates before editing. Added checks for inclusive
  local deadlines, reviewed posting revisions and verified résumé claims.

  Intake no longer queues a second delivery when a host effect returns but its
  outcome cannot be validated or saved. Unfinished attempts remain available
  for the host's interruption policy. Drupal.org issue #3637793.

  Issue #3648857: The Telephone 2 contact phone upgrade is bounded and safer to deploy. PostgreSQL now renames the stored phone column in place inside one transaction, like the other drivers do without one, instead of reading every base and revision row into memory and writing each back; converting 50,000 revision rows uses about 1 MiB instead of about 54 MiB, and no row is copied. The E.164 backfill (update 10006) no longer stops when a contact's current row and revision row disagree: it skips and records that contact, reports the count, and the contact stays on the contact phone report. The Telephone Validation retirement also waits for any configuration entity that still depends on the module. Commercial Contacts now requires Telephone `>=2.0.0, <3.0.0`; a later Telephone 2 release that only adds nullable columns is accepted, and any other storage change stops the update with the reason. Action for sites that deploy exported configuration: after `drush updatedb`, run `drush config:export -y` and commit the result before the next `drush deploy` or configuration import. The export removes `telephone_validation` from `core.extension.yml`, deletes `telephone_validation.settings.yml` and moves field validation settings to Telephone. The status report and update.php warn while the sync directory still lists the module. A new update-path test runs every update through update.php from a Telephone 1 and Telephone Validation site, and CI runs the phone storage tests against Telephone 2.0.x-dev.

  Issue #3648859: Agency can name the tenant an installation serves. The optional `agency.settings:installation_tenant` setting is validated as a UUID and can be set at Configuration > System > Agency installation tenant with the new restricted `administer agency installation tenant` permission. The `agency.tenant_context` service (`TenantContextInterface`) returns the configured tenant, else the only tenant named by Agency records, else nothing, so tenant-wide tools fail closed when the tenant is ambiguous. Hosts can replace it. Commercial Contacts adds an optional `ContactEditLinkResolverInterface` seam (`agency_commercial_contacts.contact_edit_link`; the default returns no link). Agency Contact Phone Review adds CSV and JSON exports of the contact phones needing review, behind the same permission and tenant grant as the report. Exports are logged without their values, and CSV cells that start like a formula are prefixed with an apostrophe.

  For #3648860 the new Agency Data Subject Operations module locates, exports and erases one person's commercial contact data in one tenant. Drush commands `agency:data-subject:locate`, `:export` and `:erase` require the restricted "Perform data-subject operations" permission, an explicit tenant and a named operator. Matching covers current and revision rows by normalized email or E.164 phone. Erasure is a dry run unless executed, redacts current and revision rows and the derived-phone ledger, skips contacts under configured legal hold and refuses when holds cannot be read. Every operation writes a receipt without personal values and appends it to Audit Chain. See `docs/DATA_SUBJECT_OPERATIONS.md` for coverage limits.

### Fixed
- Private CRM search excludes matches with unmapped record types or unexpected
  indexed fields before pagination. Drupal.org issue #3637788.
  CRM reviews and scoped listings can use a mapped stage-entry timestamp so
  unrelated edits no longer reset the stalled threshold. Drupal.org issue #3637789.
- Issue #3648688: Contact rollback now locks normalized phone history and refuses changes during authorization. Organization edits derive the normalized number for new or changed input and preserve the recorded value when the number is unchanged.
- Commercial conversion preparation failed on MariaDB before 11.1, which names
  the isolation variable `tx_isolation`. It now reads the right variable. CI
  runs the full functional matrix on MariaDB 10.11 with Drupal 11.4, and the
  README states the supported database engines. Drupal.org issue #3648695.
- Issue #3648855: Contact phones store an E.164 number only when the number can be read. Telephone 2 stored whatever its parser returned, so a value such as "123" became "+1123", and a stored phone that could not be read gained a false number on any later save and left the review list. One `PhoneNormalizer` service (`agency_commercial.phone_normalizer`) now decides what is readable for input checks, contact saves, the E.164 backfill and organization commerce writes: the number must parse in the phone region and have a possible length. The phone region is read at save time instead of being cached in the field definition, so a changed setting applies to the next save. `agency_commercial.phone:default_region` and the settings form accept only regions with a telephone calling code; update 11001 clears a stored region without one. Error messages give an example from the phone region, then the site's country, then the United States.

### Docs
- The development guide and one migration test module no longer name Drupal 10.x or 11.3. Agency already requires Drupal 11.4 or later; that floor is unchanged.

### Documentation
- Proposed a field visibility matrix and interface checks for relationship profiles in #3637786. Existing audience permissions are unchanged.
- Documented database requirements for migration authority and contact source
  claims, including SQLite refusals and the scope of MariaDB and SQLite phone
  storage tests. Drupal.org issue #3648695.

### Tests
- Six migration kernel tests now skip with a row locking requirement on
  unsupported database drivers. Contact phone storage tests remain enabled.
  Drupal.org issue #3648695.

## [1.0.0-alpha34] - 2026-12-18

### Fixed
- Clean-origin planning no longer refuses after a cold `cache_config` bin. `agency:origin-plan` and `agency:origin-qualify` load every compared configuration object before the PostgreSQL `REPEATABLE READ, READ ONLY` snapshot, so a cache miss cannot `INSERT` inside that transaction.

## [1.0.0-alpha33] - 2026-12-17

### Added
- Agency Host accepts an optional `agency_host.contact_lookup` service (`ContactLookupInterface`). When a host defines one, the default contact policy refuses a known contact unless exactly one personal, unrestricted record allows contact. Unknown emails are still allowed, and without a lookup the policy is unchanged.

  Binding history reads identity tokens from `agency_host.identity_tokens` once the former `chronicle_agency.identity_tokens` object no longer exists. A host that keeps its issuer in a runtime override can now complete the governed adapter retirement after uninstalling the former module.
- Contributors and assigned reviewers can page through submission revision states while inspecting one revision in detail.
- Contributors and reviewers can read weekly work, entries, edit history, timers and favorites. Commercial workspaces support statement publication, invoice drafting and revision, and amendment review. Clients can read their authorized statement summaries in the recorded language. Hosts can recover verified command receipts and the exact revision produced by an imported amendment.
- Workforce can manage grant enrollment, registrations, terminal records and rollback receipts in an existing compatible set of tables, preserving the original bytes and digests of File Gate 1.15.1 receipts.
- Assignment offers can list required credential kinds from the `agency_credential_kind` vocabulary. Accepting an offer now checks the participant's readiness inside the acceptance transaction and refuses with `participant_not_ready` when a required credential is missing, pending, rejected, expired or not yet valid. Readiness comes from a new workforce read service, is computed on each call and is never stored. Participants can also decline an offer; a declined assignment is final and keeps its history. `agency_engagement` now depends on core Taxonomy, and an update adds the empty requirement field. Without `agency_workforce`, assignment acceptance is refused.
- New optional `agency_availability` submodule stores participant availability offers and coordinator holds. Participants offer a window with capacity, timezone and a freshness instant, and withdraw their own offers. Coordinators with the `agency_availability.coordinate` permission place holds on current offers for one engagement or opportunity and release them. A stale offer reads as unknown, an ended window as expired, and competing holds or holds on withdrawn or stale offers are surfaced by a capacity read service, never resolved automatically. A hold is not an assignment. Each action is idempotent and writes minimized Audit Chain evidence in the same transaction. The ontology marks Availability, AvailabilityHold and their actions as implemented. Enabling the module creates no records.
- The optional `agency_credential` module stores credential claims and append-only verification decisions. Participants submit and renew their own claims with a File Gate evidence reference and version digest; verifiers who did not submit the claim verify or reject the current evidence; maintenance expires claims after their validity window. Renewals and expiry keep earlier revisions and decisions. Credential kinds come from a shipped, empty taxonomy vocabulary; a kind can be flagged to accept only a reference to the authoritative system's answer, as for clearances. A read service reports the current verification state for later readiness checks. Enabling the module creates no records and grants no access.
- Expense submission, review and reimbursement requests. `agency_expense` adds `submitExpense`, `approveExpense`, `rejectExpense` and `requestReimbursement`, local grants `record agency expenses` and `review agency expenses`, a list-field status, a File Gate receipt reference, an expense category vocabulary with no terms, and a payment-engine obligation queue. Only a normalized settled payment outcome marks an expense reimbursed. `recordExpense` now requires an active assignment. On upgrade, roles holding `coordinate agency expenses` receive `record agency expenses`; the review grant must be granted explicitly. Installations supply the assignment and engagement review answers through the `agency_expense.assignment_authority` service; the default refuses.
- Agency Personnel stores effective-dated employment and consulting arrangements. Coordinators propose, amend and end them, and a separate reviewer records a classification conclusion; every change is a new revision with a source for each fact, and a reviewer cannot review their own proposal or amendment. The base module adds a generic correction request: the person a record is about submits it, and only the module that owns the record applies or declines it through its own amend action. Enabling either creates no records and grants no access. Existing sites run `agency_update_10001`, which enables the core Options module and installs correction storage.
- The `agency_proposal` module now stores solicitations, compliance requirements, response drafts and submissions. Five actions write them: `recordSolicitation`, `amendSolicitation`, `decideBid`, `draftResponse` and `submitResponse`. An amendment is a new solicitation revision with a new set of requirement rows; earlier rows are kept. Submission requires an approver who is not the author, coverage of every mandatory requirement, and either an open deadline or a recorded late reason. Submissions are immutable and pin the response revision digest; the only adapter is a manual verified receipt. Requirement categories and submission channels are host taxonomy terms. Enabling the module creates no records.
- `agency_roster` stores roster participation and implements `joinRoster`, `pauseParticipation`, `resumeParticipation` and `departRoster`. Each transition appends a revision with its state, actor, reason and effective date. Joining requires a Discovery relationship that moved forward with an active entitlement. Pausing changes no access. Departure queues an offboarding handoff intent and leaves open obligations alone. Transition reason codes use an optional taxonomy vocabulary that ships without terms.

### Changed
- The ontology contract (draft v0.2.0) records the Slice 5 decisions as proposed types and actions: credential claims with append-only verification, availability offers and holds, roster participation, expense submission and review, proposal solicitations through submission, personnel arrangements and a generic correction request. Actions can declare submission criteria over declared links, and the contract test refuses a criterion that names an undeclared link. Nothing new is registered or installed.
- Slice 5 behavior now follows the product decisions recorded in `docs/S5_OPEN_QUESTIONS.md`. The roster read flags a participation `access_suspended` when the entitlement behind its join is later suspended or revoked; the participation stays. Roster, availability, credential, expense, personnel, proposal and correction records block module uninstall until a reviewed retention procedure removes them; an empty install still uninstalls. A pending correction on an ended arrangement can be declined but not applied. Anyone who authored an arrangement revision since its most recent review cannot review it. Refused and failed payment outcomes are recorded on the reimbursement obligation, and the expense stays `reimbursement_requested`. Availability capacity is measured in hours: a hold now requires a `quantity` and is refused with `capacity_exceeded` beyond the remaining capacity, and the read conflict `competing_holds` is replaced by `holds_exceed_capacity`. Proposal submissions keep the recorded time and can store an optional `delivered_at` from the receipt. `agency_proposal_update_11001` adds that field where proposal is already installed; earlier submissions keep their recorded time. `agency_availability_update_11001` adds the hold quantity; earlier holds reserve their whole offer until released or expired.

  Slice 5 hardening. The roster and availability grants are now readable permission strings, `coordinate agency roster` and `coordinate agency availability holds`; post-updates move the earlier `agency_roster.coordinate` and `agency_availability.coordinate` grants on existing roles, and every implemented Slice 5 ontology permission id now names the exact permission its module defines. Expense review checks `approver_reviews_engagement` inside the expense transaction through a new locked assignment authority read in `agency_engagement`, behind a shared interface in the base module; the expense module ships the adapter as its default. A new `attachAssignment` action lets an owner attach an assignment they hold to a drafted expense recorded without one. Assignment acceptance now locks the credential claims and decisions that readiness reads, so a rejection committing at the same time cannot slip through. Corrections, credentials, availability offers and expenses share one person-binding port, `agency.person_binding`, which replaces the correction subject and credential principal services. Roster, availability and credential evidence now use the base `MinimizedOutbox`; availability evidence gains the null `revision_id` field the ontology declares. README and architecture wording no longer calls credential, availability and roster scaffolds.

### Fixed
- Include the verified engagement identity with each document source so grouped statements can freeze translations for the correct entry.

  Staff statement and invoice reads can now resolve retained presentation inside the authorized provider transaction.
- Exclude approved nonbillable time from the entry list for a new hourly invoice draft.

## [1.0.0-alpha30] - 2026-12-14

### Added
- Agency-owned personnel grant ledger storage for enrollment, coordinates,
  terminal kills and disposition receipts, without transferring File Gate
  mint authority or enabling client-access.
- Agency-owned signed-document mapping storage with unique envelope, open-slot
  and idempotency constraints, without transferring host mapping authority.

### Changed
- Require Drupal 11.4 or later and PHP 8.3 or later. Drupal 10.6 and 11.3 reached
  end of life on 2026-12-11, and current security advisories block installing
  Drupal 10.6. CI now tests Drupal 11.4 on PHP 8.3 and Drupal 11.5 on PHP 8.4,
  each with MySQL and PostgreSQL.
  Migration kernel tests enable core's `text_with_summary` module where it
  exists, because Drupal 11.5 moved that field type's config schema out of the
  Text module.

## [1.0.0-alpha29] - 2026-12-12

### Added
- Add ContactHistory population copy for ID-preserving commercial contact and
  Organization commerce restoration with empty-or-exact fencing, inverse proof
  and retained lineage manifests.
- Assigned storage-free clientProfile feed composition
  (`ClientProfileProjection`) beside commercial-account scalars. Distinct
  from personProfile; invitation, opportunity and payment-engine keys stay
  absent.
- Assigned storage-free payment-read and collection policies beside commercial
  feeds, and claim-scoped résumé access qualification for recruiting. Moneta
  execution stays separate; career applications remain Slice 2, not intake.
- Own portable write-once intake attribution snapshots for mapped SQL storage,
  keeping provenance normalization and page resolution as host adapters.
- Own portable delivery-marker reads for mapped key-value collections, classifying
  absent, pending, delivered and withheld values without loading submissions.
- Own durable SQL dispatch-key occupancy and digest binding for mapped storage,
  keeping the default hatch unavailable and Memory test-only.
- Qualify host intake mappings before wiring outbox actions, request delivery and
  governed tools, keeping Unavailable defaults closed until composition succeeds.
- Own portable outbox action coordination and pending delivery recovery for
  submitted, retried, failed and recovered intake intents without duplicate
  effects. Host Webform presentation and JSM gateways remain adapters.
- Agency-owned staff invitation digest custody keyed by collection and
  digest, with failure-first copy/reconcile proofs and no authority cutover.

### Changed
- Coordinate scoped source-claim custody inside ContactHistory so contact
  population copy fences roots, private commerce and claims together with a
  shared inverse proof.
- Move the reviewed OpenID Connect binding-writer pin to 3.0.0-alpha11 and
  refresh BindingHistory writer hashes. Already-qualified alpha9 coverage must
  be requalified.

## [1.0.0-alpha28] - 2026-12-11

### Added
- Add closed native time amendment and command-receipt inverse helpers, and keep retained amendment custody proofs when cutover materialization advances the accepted entry head past an imported retained_source pin.

## [1.0.0-alpha27] - 2026-12-10

### Added
- Add a native time history importer for preflighted mappings under an active migration cutover fence. Exact identities, revision fields, tenant ownership and history are verified; ordinary entity saves and restores remain restricted to their authorized commands.

## [1.0.0-alpha26] - 2026-12-10

### Added
- Renew withdrawn assignments as revision-checked offers requiring fresh participant acceptance, preserving identity and history with atomic required evidence.
- Add bounded discovery of the current participant's own assignment offers without granting recording or review access.
- Allow explicit historical own timer reads for stable retry context, retaining current owner and immutable lineage checks.
- Add explicit civil-week submission, private return reasons and same-identity resubmission with retained membership history and atomic correction release.
- Preserve existing instant-period semantics during schema upgrade without guessing historical civil weeks.
- Add native private-time copy, split, move and compensating undo with revisioned edit history, current assignment checks and atomic evidence rollback. Install empty edit storage without adopting pre-existing tables; retain populated history during uninstall.
- Acquire installation authority before the native writer mutex, preserving a consistent lock order through command and read transactions.
- Add bounded native engagement, assignment, submission and timer reads with explicit coordinator/contributor/reviewer scopes. Retained revisions require current assignment access and unchanged identity; submission reads validate exact member pins before projection.
- Expose declared entry provenance to its authorized owner without expanding linked private entities or enabling legacy fallback.
- Allow installations to validate required supplemental command context before commit, including exact retries, with rollback on refusal and current authority rechecks.
- Keep supplemental authored-prose work inside current native source authority and its owned transaction, with closed field projection and retained field-access restrictions.
- Expose explicitly resolved timer route identifiers and authorized immutable submission member projections without generic entity access.
- Retain proposed corrections to accepted time for separate review, preserving prior entry and document history with exact revision checks, private reasons and atomic required evidence.
- Add guarded empty amendment storage and retention protections without inferring legacy histories.
- Enforce configured field restrictions on complete private projections and changed business fields, including private amendment reasons and proposal content.
- Preserve explicitly proven imported assignment authority separately from voluntary acceptance. Retained grants require immutable generation-bound custody, remain limited to their original work and capability, and are rechecked through commit. Explicit acceptance and revocation retain history; ordinary offers cannot mint imported authority.
- Add nullable authority provenance with an ownership-checked upgrade that does not infer historical consent.
- Require purpose-specific custody for original imported submission member and amendment source revisions, without inventing past approval events or relaxing current mutation states.
- Add bounded current approved time projections for statement publication and invoice preparation. Require the explicit commercial permission and current non-self reviewer assignment, apply field policy, and expose only public line fields and their exact prose hashes.
- Allow an installation to freeze document presentation from authorized immutable public source descriptors inside the native command transaction. Capture runs once on the initial statement mutation; required retained presentation is verified on retries without recomputing it. Source language and field hashes remain explicit, and callback failure or source drift rolls back the operation.
- Expose verified native engagement IDs on assignment reads without inferring cross-store identity.
- Retain immutable hourly invoice drafts with exact approved entry revisions, exclusive claims, complete supersession, and current reviewer authorization. Required document presentation commits in the same transaction; retries retain the original presentation.
- Add bounded unbilled-entry, invoice-list, and revision-preview reads with field-policy checks. Invoice drafts have no payment or paid transition.
- Install empty invoice and claim stores during upgrade, refusing pre-existing storage without qualified ownership and preserving existing time history.
- List issued statements through a bounded engagement index, requiring current authority for every grouped engagement and exact retained membership. Required callbacks cannot replace inspected or newly issued membership.
- Derive the new index only from validated existing native statements during upgrade, without rewriting snapshots or importing legacy documents. Expose the guarded creation timestamp on staff statement and invoice reads.
- Require Field Guard 1.3.12 so actual base-field entity context is used for configured field policy.
- Discover bounded pending amendments under a current engagement reviewer assignment, excluding self-review and applying field policy to the returned identities and pending-state predicate. Private proposal details remain behind the existing authorized amendment read.
- Add atomic timer stop, switch and separately authorized draft recovery with explicit timezone provenance, immutable materialization pins and exact retries. Retain anomalous raw intervals without creating time.
- Preserve revocation-stopped timing separately from explicit discard; current owners can inspect their raw sessions after assignment loss while materialization still requires an accepted assignment.
- Add timer provenance fields without guessing missing historical entry pins; preserve prior UTC timer semantics during upgrade.

### Fixed
- Preserve private invitation SMTP qualification across supported SMTP configuration layouts, refusing debug logging and advanced transport overrides.

## [1.0.0-alpha25] - 2026-12-07

### Added
- Add a reviewed PostgreSQL operation that preserves qualified binding history
  when retiring the former Discovery adapter's metadata-only schema slot.
- Support stored inquiry drafts through native contact, opportunity and activity writers with fixed owner scope, typed references and verified receipts.
- Preserve runtime identity enrollment when Drupal uses a previously installed storage schema.
- Add explicitly guarded native contact claim append and bounded reads over retained custody, preserving source bytes and root identity. Refuse replaced transaction scopes before writes and unwind retained child scopes on rollback.
- Compose stored-source claims with native exact matching, immutable retries and required evidence, rechecking eligibility and private comparison values before returning.
- Add an explicitly composed native contact matcher over people and current private Organization commerce, preserving exact ambiguity, review hints, tenant boundaries and fresh restriction decisions.
- Add an operator-confirmed merge for typed native contacts, with retained history, atomic reference updates and required evidence.
- Add explicitly composed native opportunity conversion with controlled person and Organization client linkage, existing signed-document/account providers, exact retry and transactional rollback.
- Retain account issuance proofs without repairing missing receipts or changing the original request, and verify current provider fields, selected history and signed-file bytes across conversion callbacks.
- Let explicit client eligibility govern pending accounts independently of login activation, and support scalar or reference-backed profile bundle fields.
- Let a generation-bound migration participant qualify and replay a complete split-layout domain. Require the expected generation for nonempty work and refuse overlaps with the standard entity journal.
- During a projected reversal, accept a native activity owner only when it repeats the verified creator identity retained by the source activity.
- Let a bound rollback participant prove an unchanged domain with split entity layouts. Require full baseline verification and refuse journaled changes without a qualified replay path.
- Store revisioned engagement commercial terms and apply the billable default when recording time. Closing an engagement to new time refuses new entries and timers while allowing corrections and completion of open timers.
- Preserve exact zero-second lines when qualifying frozen historical statements against their retained source revisions.

### Changed
- Signed billing evidence accepts explicit opportunity document-field mappings
  and verifies native provider and client UUID bindings while preserving the
  existing evidence digest and source-field defaults.
- Account storage adapters can require current authority inside every issuance,
  verification, registration and retirement transaction, including retries that
  allocate no new account number.
- Scope tool opportunity lists to the installed native tenant and owner field when explicitly composed, preserving queue and seat limits and rechecking scope after projection.
- Expose the issuance-stable conversion subject proof so reviewed client and
  signed-document predicates can remain verified across an enclosing command.

### Fixed
- The authority Drush command can use an explicitly selected active Drupal operator for permission checks and audit attribution.
- Accept sparse contact addresses during native validation without weakening callback mutation guards.
- Apply trusted installation scope to commercial review bounds, batches and queue counts so native tenant reviews exclude unrelated records. Keep existing unscoped mappings compatible and reject malformed scope configuration.
- Use the missing-record response for private identity and contact refusals in
  the Discovery JSON API. The coordinator's contact search shows the same
  empty result for a refused or missing match.
- Let explicitly enrolled native CRM writers keep their shared ID reservations after legacy removal.

### Docs
- Keep the Agency test coverage guide independent of a host project's tracking systems.

## [1.0.0-alpha24] - 2026-12-02

### Added
- Add optional shared ID allocation to commercial account issuance, billing
  reviews and operating-run scheduling. Enrolled source and native tables share
  one monotonic stream per responsibility, with current authority and exact enclosing
  transaction checks. Default writers remain unchanged until explicitly composed
  with the complete table mapping and a qualified host fence.
- Native activity append, authorized replay and operator correction preserve
  original-input receipts, copied history, protected identity and prior revisions.
  Explicit command composition retains default write refusal. Competing receipt
  claims use the same transactional protocol on PostgreSQL and MySQL.

  Explicit native opportunity stage movement preserves progression and holding
  rules, requires current transition permission and commits required activity
  with the opportunity revision. Final checks retain stage history, activity and
  receipt evidence through all composed callbacks. Default writers stay disabled.
- Add optional native person-contact create and update commands with current
  actor and owner bindings, ordinary-field limits, revision checks and required
  transactional evidence. Explicit composition must install the same instance
  as the contact write guard; direct saves remain denied outside its operation.
- Reuse commercial validation and save rules with the native split merge edge.
  Require shared identity storage on the command connection, reject changed
  transaction scopes and verify approved fields against stored base and revision
  rows before commit. Keep successful creation observable if later cache cleanup
  fails. No default writer, authority transfer or production fence is enabled.
- Add explicitly composed native opportunity create/edit commands with current
  policy, typed contact references and required transactional evidence.

- Refuse unqualified native pipeline saves; preserve controlled state and verify
  stored history, ordered fields and independent provider identities after callbacks.

  Person edits now verify the selected preceding revision after callbacks.
  Opportunity edits also freeze its numeric identity, so a retained callback
  object cannot redirect history verification to another revision.
- Add optional organization-contact create and update commands that save one
  Organization root and matching private commerce revision atomically, with
  separate access checks and required transactional evidence. Private labels
  never automatically become shareable names. No default writer is enabled.
- Preserve selected history and existing client bindings, reject incomplete
  merge bindings, and verify stored root/component values before commit.
  Share transaction and storage verification with person-contact commands.

### Changed
- Allow explicitly enrolled shared-identity pipeline storage to participate in
  guarded history preflight, copy and reconstruction on the exact same database
  connection. Keep custom or unknown handlers refused and grant no writer or
  authority enrollment automatically.

## [1.0.0-alpha23] - 2026-12-02

### Added
- Add retained native stores for account reservations, intake receipts, operating
  work and billing instruction custody. Provide guarded complete-population copy
  and exact reconciliation without executing work or enabling ordinary writers.

## [1.0.0-alpha22] - 2026-12-02

### Added
- Preserve original activity request fingerprints in native commercial custody.
  Add guarded complete-population receipt copying with exact retry, callback
  rollback and current readback, plus update and uninstall retention safeguards.
- Preserve ordered person and organization contact identities on native
  opportunities, including duplicate links and revision history. An additive
  update installs the new field without rewriting existing opportunity values.
  Identity verification, authorized writers and population copying remain separate.
- Copy complete qualified pipeline histories into native current and revision
  tables with exact SQL readback and source reconstruction. Required guards and
  evidence remain inside an owned rollback boundary; retained child transactions,
  changed history, extra dedicated rows and unreviewed physical layouts refuse.
- Retain per-root pipeline reconstruction metadata and revision digests in the
  common migration lineage format. Reconstruct complete native history from
  guarded locking reads without retaining business field values, and refuse
  changed, missing or additional stored rows and mismatched lineage.
- Preflight complete pipeline histories into native Opportunity and Activity values
  with explicit identity bindings and exact inverse reconstruction. This helper
  does not persist records or change writer authority.

### Changed
- Widen native activity summaries and occurrence seconds to preserve full source
  text and four-digit UTC years. The installed upgrade keeps existing current and
  revision values unchanged, including nulls and pre-1970 timestamps. Occurrence
  values now use signed 64-bit integer storage instead of the core timestamp field.
- Add optional native CRM values, provider identities and revision author/log metadata with a guarded additive installed-data upgrade. Preserve existing histories and leave newly added values empty until explicitly supplied.

## [1.0.0-alpha21] - 2026-12-02

### Added
- Provide portable opportunity and activity field definitions with explicit
  reference targets, revisionable values and read-only intake attribution.
  Consumers retain their installed names, labels, access and selection handlers;
  no storage registration or authority transfer occurs.

## [1.0.0-alpha20] - 2026-12-02

### Added
- Retain structural contact reconstruction metadata in the existing migration
  history-manifest format without copying private business field values into the
  map. Reconstruct from current guarded native storage and refuse manifest drift.
  Separate private reconstruction authorization from complete-value restoration
  authorization; both defaults refuse. Host population orchestration remains
  separate qualification work.
- Reconstruct restored contact histories from current native rows and private Organization commerce values, using only structural metadata from the reviewed source map. Detect missing history, tenant drift and callback changes; expose actual changed values to exact reconciliation instead of echoing the source fixture. The default migration reader refuses without qualified authority.
- Restore preflighted native contact roots with exact source identities, typed revision values and current selection under an explicitly qualified restoration guard. Refuse conflicting history, changed retries and callback mutations; preserve required-evidence and caller rollback. The default guard refuses, and complete source, commerce, claim and inverse migration remains separate.
- Add optional private workforce Organization and commercial contact storage with retained revisions, shared contact identity reservations and refusing default writers; preserve absent names and deny generic access and history deletion.

  Persist private Organization commerce values under the same root UUID and revision identity, with typed lossless fields, independent root/property access, immutable retries, required transactional evidence and retained-history protection.

  Keep a direct shared-identity reservation in the caller's root transaction, and move enrolled PostgreSQL sequences and MySQL counters past that number without rewinding them or committing the caller's write.

- Finish an enrolled entity save when a field asks to be written again, and accept the revision that save just reserved when a hook saves the same record.
- Scope assigned revisions to the active save of the exact entity object, so a stale clone cannot borrow another save's revision. Read live MySQL counters with unquoted table-name values.
- Preserve reviewed contact source claims in private migration custody, including
  pending claims, exact payload text and source keys distinct under database
  collation. Require current tenant/root bindings and a qualified copy transaction;
  reject conflicting retries and callback drift, retain evidence atomically, and
  block routine removal while claims remain. Installed-storage verification now
  reconstructs the complete contact source envelope from native roots, commerce
  history and retained claims. Full host copying and authority qualification remain
  separate ([#3637787](https://www.drupal.org/project/agency/issues/3637787)).
- Hidden experimental module scaffolds and scope documents for API, MCP, CRM,
  billing, time, personnel, credentials, availability, roster, portal, proposals/RFPs, JSON:API
  and GraphQL within the Agency package. No routes, tools, domain schemas or
  permissions are registered by the scaffolds.
- A complete capability inventory and integration acceptance for File Gate,
  Field Guard and Audit Chain, preserving existing module ownership and
  replaceable payment engines.

### Fixed
- Refuse contact-history reconstruction when current base fields disagree with
  the selected revision. Both person contacts and organizations now detect
  base-only or revision-only drift before verifying retained migration lineage.
- Refuse migration copier callbacks that lose or replace transaction scopes
  before writing lineage, progress or evidence. Retained savepoints roll back
  with their batch, and a lost caller transaction cannot receive new failure
  receipts. Existing interrupted-run resume behavior remains available.

## [1.0.0-alpha19] - 2026-12-02

### Added
- Extract immutable source-event contact claims and bounded private reads, preserving first claims across retries and caller rollback while refusing changed contact selection and revoked readers.
- Refuse claim creation when a locking read observes a newer contact revision than the transaction snapshot, including concurrent restriction changes on MySQL.
- Add current-coordinator assignment revocation with retained revisions and atomic open-timer cleanup. Revoked assignments refuse contributor and reviewer operations, including retries.
- Add atomic native bulk time review for up to 25 inspected submissions, with complete current-access and revision preflight, exact retry binding and rollback of every record and evidence row on a later failure.
- Private revisioned engagement, assignment, time entry, timer and submission stores now support explicit native commands, current assignment access, retained history and atomic retry/evidence receipts. Default authority refuses; registration does not transfer existing host records. Client-journal updates remain scoped to their own tables, and populated native time history blocks routine uninstall.
- Build ordered public statement snapshots from exact approved entry projections, retaining zero seconds, explicit budget provenance and negative balances while refusing private fields, duplicate entries and inconsistent work titles. Authorization, immutable persistence and document rendering remain explicit host boundaries.

### Changed
- Extract exact contact lookup with unchanged ambiguity and review-hint semantics, refreshing stored restrictions before projecting contact eligibility.
- Move reviewed contact merging into an explicit mapped commercial writer, preserving identity, revision history, ordered opportunity references and claims with required evidence rollback and current authorization on retries.
- Own the complete source-compatible commercial contact field definitions, preserving revision settings, original email and merge values, restrictions, attribution fields and form widgets. Hosts retain their entity registration and client-selection adapter.

- Compare the locked identity and revision before commercial edits and direct saves, refusing stale transaction snapshots without leaving a cached older record.

  Add fenced shared ID and revision reservations for source and target populations, with exact retries, transactional rollback and retained allocation history. Namespace enrollment remains unavailable until the host supplies complete qualified writer coverage.

  Provide explicitly enrolled source and target SQL storage that reserves every new ID and revision in a shared namespace, preserves prior revisions, refuses stale or caller-selected identities, and rolls back reservations with failed saves.

- Persist immutable native time statements from exact accepted entry revisions, with frozen public prose, integer seconds, current publisher/reviewer authority and transactional evidence. Keep client transport, source copying and payment settlement separate.

  Extract mapped service-request delivery into Agency Intake, preserving durable duplicate protection, pending reconciliation, definitive-failure retry and existing host receipt identities. Vendor transport, source eligibility and tenant mappings remain explicit adapters.

### Fixed
- Refuse a source claim when the locked current exact email match is not the snapshot contact, or when that row's restriction, mailbox, client link, label, or organization differs from the snapshot.

### Tests
- Keep bounded evidence-recovery qualification on its synthetic clock across signing-key configuration changes, with deterministic filler order and unchanged health assertions.

## [1.0.0-alpha18] - 2026-12-01

### Added
- Add mapped verified-inbox association with exact identity preservation, current authorization and identity-collision checks, and atomic draft/evidence persistence. Keep provider authentication and local account/profile policy in explicit host adapters; association never binds, sends or grants access.
- Add mapped client dispatch and resend phases with worker fences, immutable identity binding, durable unknown delivery before transport and bounded invitation replacement. Hosts retain external effects, current policy and authentication.
- Install private client-access journals with exact principal uniqueness and
  retention protection, and compose approval validation inside owned dispatch
  and acceptance transactions on PostgreSQL and MySQL.
- Preserve exact opaque subjects when classifying invitation status, including
  across case-insensitive database comparisons.
- Added a mapped client Profile replacement journal that preserves prior context, revokes old invitations and requires fresh approval without changing the verified identity or reactivating a terminal grant.
- Add hourly invoice draft rules for exact-second integer pricing, complete revision claims and public-only entry projections. Hosts retain current authorization, transactional claim persistence and frozen presentation; payment execution stays behind an independent engine.

### Changed
- Move invitation consumption and existing-grant activation behind an explicitly mapped acceptance journal with current principal/approval callbacks, terminal-state and expiry refusal, atomic required evidence and callback-drift rollback. Identity binding, transport and provider registration remain outside the journal.

## [1.0.0-alpha17] - 2026-12-01

### Added
- Add a mapped client notification journal for authenticated capture events, operator transport observations and synchronous receipts, preserving replay identity, current authorization, definitive outcomes and atomic evidence without sending or granting access.

### Changed
- Own local client-access submission, approval revisions, terminal-grant reapproval and known pre-dispatch retry intent through installed-table and current host-policy adapters. Preserve atomic evidence, identity reservations, explicit expiry, delivery reconciliation and denied access until the separate acceptance ceremony.
- Extend the mapped client request journal with suspension and bounded denial-evidence recovery. Preserve immutable denial attribution, isolate SQL audit failures through the qualified savepoint boundary, and drain only valid queued evidence without restoring access or sending notifications.

## [1.0.0-alpha16] - 2026-12-01

### Changed
- Extract current client-grant and invitation-status reads behind explicit storage and host eligibility adapters, preserving simulation isolation and current approval predicates.

### Fixed
- Correct the unregistered time ontology to preserve exact integer seconds and session revision history. Align transfer guidance with those accepted source constraints and contributor-wide timer exclusivity; provider registration and migration authority remain unchanged.

## [1.0.0-alpha15] - 2026-12-01

### Added
- Own bounded private-time entry reads over explicit installed storage and current contributor authority. Bind historical revisions to the authorized current entry, freshly revalidate selected history, retain engagement/owner/voided filters and refuse changed authority or source during projection. Complete read transactions before returning, preserve PostgreSQL caller-owned outer scopes and require an explicitly configured owned MySQL root to exclude hidden isolation overrides.
- Own signed-document state transitions and attach leases over explicit installed PostgreSQL/MySQL mappings. Preserve one-row expected-state CAS, database-clock expiry, live-lease exclusion, terminal slot release and caller-owned rollback; restrict supplemental writes to document evidence columns. Keep authorization, protected attachment and signed audit in required caller adapters.

### Changed
- Move durable client request preparation, exact retries, minimized inspection and cancellation into an explicitly mapped Agency journal. Preserve denial and queued evidence when audit delivery fails.

## [1.0.0-alpha14] - 2026-12-01

### Added
- Add an explicitly composed, bounded commercial hygiene review with resumable checkpoints, private count projection and current profile validation. Share opportunity queue predicates while preserving caller access and result bounds. Installed coverage qualifies recovery, retry bounds, stale profile caches, visibility and queue scope, including independent PostgreSQL worker contention.
- Own bounded commercial tool requests through explicit credential, lock, storage and evidence adapters. Enforce strict operation inputs and fixed disclosure fields, preserve persistent request budgets across denied mutations, and complete transactions inside the required denial boundary so deferred commit failures cannot bypass denial evidence.

  Own bounded private commercial search, current metadata comparison and pagination after access checks through explicit backend and source-authority adapters. Refuse oversized provider batches and authorization withdrawal without disclosing partial results.

  Own bounded commercial tool opportunity listing and current billing checklist lookup through explicit installed mappings. Preserve owner/prospect restrictions, reject duplicate or stale profile authority, and refuse credential, assignment, source-record or client-role drift before returning private projections.
- Own private-time command transactions and durable retries through explicit installed storage, current authorization, serialization and evidence adapters. Recheck authority before replay, refuse changed input under the same scoped key, and roll back failed writes or deferred commits before returning a result. Validate exact receipt replay before commit, preserving float types and refusing unsupported shapes. Preserve caller-owned outer transactions and leave installed entity providers unchanged.

## [1.0.0-alpha13] - 2026-12-01

### Added
- Preserve billing revocation when no opportunity evidence has been selected or the evidence source is unavailable; approvals still require a positive opportunity and current evidence.
- Own durable operating-run claims, current credential checks, bounded context and draft receipts, retry fencing and required transactional evidence through explicit installed queue adapters.
  Add mapped operating recommendation reviews with current operator authority, bounded credential-free projections, locked immutable decisions, exact retries and required transactional evidence.
  Add mapped durable operating schedules with atomic queue/cursor persistence, bounded catchup, shared worker exclusion, preserved live claims and explicit transaction completion on repeated polls.
  Current locking queue reads prevent stale MySQL caller snapshots from replacing active leases or modifying completed results. Scheduler coalescing locks all supported seats so a reassigned routine cannot race its former seat.

### Changed
- Move current signed billing evidence qualification into an explicitly mapped commercial owner, preserving revision and private-byte digests, current identity and file-access adapters, account reconciliation and locked source reads.
- Move current billing review tokens, inspection and status into the commercial review owner, checking authorization under the subject lock and reporting transaction completion failures before returning a result.
- Bind instruction evidence and machine collection eligibility to exact current review, subject, account and conditional facts without changing stored instruction snapshots or borrowing operator permissions.
- Qualify existing conversion identities, signed document revisions, private files and account subjects through mapped current storage, preserving caller transactions and refusing stale cached approvals.

## [1.0.0-alpha12] - 2026-12-01

### Changed
- Extract immutable one-off billing instructions behind mapped storage and current source adapters, preserving exact money, held dispatch, scoped authority and atomic evidence. Revalidate prepared amount bounds independently of the authenticated confirmation, bind the original expiry to a server-side signing key, and report deferred transaction failures before success.
- Add mapped commercial billing review persistence with current evidence and reviewer checks, exact replay identity, outage-safe revocation, subject-wide writer exclusion and required transactional evidence.
- Correct the commercial transfer inventory to distinguish registered opportunity, activity and intake storage and explicitly constructed writers from default refusing services, unqualified host transfer and unchanged authority gates.
- Add mapped receipt-derived record writes with bounded new drafts, exact contact claims, original and monotonic attribution, current inbound flags and required guarded persistence.

## [1.0.0-alpha11] - 2026-12-01

### Added
- Add an explicitly mapped account-number writer with immutable assignments, legacy reservation, durable request bindings and retirement, preserved revisions, save/issue exclusion and required transactional evidence. Host adapters retain current issuer permission, subject eligibility and configured prefix.
- Added mapped opportunity conversion with atomic account and contact linkage,
  current authorization on retries, required evidence rollback and independent
  database writer exclusion. Identity and signed-document policy stay adapters.
- Add mapped revision-checked commercial edits with current authorization, guarded persistence, required-evidence rollback, independent writer exclusion and cache recovery when an enclosing transaction fails.
- Add mapped commercial record validation with current owner and reference adapters, enforced Drupal field constraints and stage and activity-parent invariants.
- Add explicit outbox receipt persistence with original-input preservation, transaction-aware claims and state/attempt fencing that prevents late workers from replacing newer outcomes.
- Add explicitly mapped quarantine receipt classification and atomic release, preserving stored state through edits and rolling back intent on evidence or commit failure.

### Changed
- Separate Moneta response translation from the normalized commercial dispatch outcome contract. Preserve the existing response API, claim identity, retry keys and bounded failure codes. Qualify a synthetic alternative engine response through durable dispatch, and clarify merchant invoice versus payment-engine ownership.
- Add a mapped commercial storage save guard with current locked authorization, automatic revision preservation, scoped protected-field exceptions and required transactional evidence.
- Refresh locked ordinary-edit and conversion records before current authorization and identity checks so cached snapshots cannot permit stale writes.

### Fixed
- Refresh serialized commercial reads before account eligibility and immutable-identity checks, pipeline stage changes and activity replay authorization so cached entities cannot override current storage.

## [1.0.0-alpha10] - 2026-11-30

### Fixed
- Preserve reasoned backward pipeline corrections while rejecting skipped forward stages and stale revisions. Complete unmatched linked-only intake as a durable no-op; keep failed claim adapters retryable.

## [1.0.0-alpha9] - 2026-11-30

### Added
- Provide typed contact source fields and a PostgreSQL field-upgrade adapter
  that preserves current and historical phone values using Drupal's actual
  column mapping, with transactional rollback and writer exclusion.
- Recover rejected PostgreSQL COMMITs on the Drupal 10.6 lifecycle for contact
  upgrades and instruction dispatch, preserving failure callbacks and retry.
- Add saved inquiry authorization and tokens, durable opportunity receipts and
  transactional source review adapters, with host-supplied permission, storage,
  delivery-observation and required-evidence ports.

- Preserve the original deferred PostgreSQL COMMIT error and recover the intake
  connection before retry, without exposing a success receipt.
- Add an instruction-dispatch storage adapter that commits retry claims and
  required evidence before transport, rolls back failed evidence writes, and
  rejects outcomes from expired attempts after another sender has reclaimed the
  instruction. Existing source IDs and external command keys are preserved.
- Add a saved-receipt intake draft coordinator with PostgreSQL writer exclusion,
  original receipt replay, claim-only and restriction handling, existing inbound
  reuse, attribution and transactional required-evidence writes through explicit
  host policy and Entity API adapters.

- Refuse missing claim results without committing a receipt, and keep ambiguous
  contacts out of client activity histories.
- Add revision-locked pipeline transitions and actor-bound activity append with current replay authorization, required evidence, concurrent-writer exclusion and failed-commit recovery.
- Require an original activity input receipt for exact retries; preserve historical rows without inventing their request input. Reject same-stage and backward active transitions while preserving reasoned reopening.
- Extract personnel read and role-change audit collection into Agency Workforce,
  retaining Field Guard verdicts and minimized signed Audit Chain events.
  Adapters declare audited permissions and resolve personnel subjects explicitly.
- Accept source-language configured inquiry choices through the shared validation and saved-subject contract, with bounded label sanitization and real Webform receipt coverage.

## [1.0.0-alpha8] - 2026-11-30

### Added
- Port the conservative contact-email key, Gmail review hint, and
  role-versus-person mailbox classifier into agency_commercial. Keys never
  strip dots or plus-tags. mailbox_kind is a mailbox kind, not an
  organization discriminator. Drupal.org issue 3637788.
- Add deny-closed inquiry validation and business submission mapping.
  Generic intent and platform choices fail closed without a required
  product catalog. The mapper drops private fields and refuses staff
  and hiring form ids. Overlay catalogs stay host. Drupal.org issue
  3637788.
- Add deny-closed intake outbox and policy ports. Missing tenant claims
  use missing_tenant_claim. Missing and foreign intents share not_found
  without a payload. Drupal.org issue 3637788.
- Add fail-closed intake policy validation without a live catalog.
  Injected catalogs and explicit declarations fail closed. Overlay
  catalogs stay host. The deny-closed policy hatch is unchanged.
  Drupal.org issue 3637788.
- Port a generic intake proxy-signal verifier into agency_intake. Only a
  fresh HMAC bound to the exact request body can add suspicion. Empty
  secrets and stale timestamps never trust. Drupal.org issue 3637788.
- Add deny-closed queued-delivery and governed-tools hatch ports.
  Missing tenant claims use missing_tenant_claim. Missing, foreign
  and consumed keys share not_found without a payload. Pending
  occupancy reuses UncertainDelivery. Drupal.org issue 3637788.
- Port bounded operating-draft receipts into agency_commercial. Unknown
  fields, undisclosed evidence, markup and oversized text fail closed.
  Equivalent property order produces the same receipt. Drupal.org issue
  3637788.
- Port the civil-time operating schedule into agency_commercial. Stable UTC
  occurrence keys refuse unbounded catch-up and malformed configuration.
  Missing DST hours invent no run; repeated hours keep distinct keys.
  Drupal.org issue 3637788.
- Add a ticket submission mapper that copies allowlisted public fields
  and caps priority at Medium. Unexpected private fields are dropped.
  JSM option ids and customfield keys stay host. Drupal.org issue
  3637788.
- Add deny-closed commercial record and contact-match ports. Missing
  tenant claims use missing_tenant_claim. Missing and foreign records
  share not_found without an entity payload. A claim never creates an
  opportunity. Access-checked opportunity, activity and intake queries
  stay empty while rows exist. Drupal.org issue 3637789.
  The query denial uses procedural hooks so it also applies on Drupal
  10.6.
- Add route-name eligibility for commercial opportunity, activity and
  agency_commercial prefixes. Host wl_crm, entity.crm and pipeline
  view names stay host. Optional cache metadata records the route on
  both a hit and a miss. Drupal.org issue 3637789.
- Add ratified commercial vocabulary, a tool payload adapter and a private
  search projection for opportunity and activity. Tool payload preserves
  omissions and retry keys. Search metadata never reads notes or unrelated
  types. Drupal.org issue 3637789.
- Add unit proofs that the deny-closed contact-match hatch uses
  missing_tenant_claim and not_found without a payload. A claim never
  creates an opportunity. Live merge stays host. Drupal.org issue
  3637789.
- Register internal agency_opportunity, agency_activity (revisionable per
  accepted D4) and agency_intake_submission with deny-all access and
  identity-preserving storage. Opportunity amount is stored when supplied
  and never invented. No routes or granting permissions. Drupal.org
  issue 3637789.
- Add bounded operating seats, typed lifecycle action inputs and a
  deny-closed operating-run hatch. Steward, intake, delivery and
  renewal are work-queue seats, not portal roles. Unknown seats and
  unknown action keys fail closed without dumping payload. Live claim
  storage, cron and MCP tool definitions stay host. Drupal.org issue
  3637789.
- Add a deny-closed private-search hatch. Lookup and filter require a
  tenant claim, then share not_found without query text or client
  account numbers. Typesense, Solr and live indexes stay host.
  Drupal.org issue 3637789.
- Add operating-seat isolation rules and deny-closed seat-provisioner
  and account-issuance hatches. Steward, intake, delivery and renewal
  are not portal roles. Unbounded owner scope and unknown seats fail
  closed. Machine credentials never inherit human grants. Live user
  provisioning stays host. Drupal.org issue 3637789.
- Port storage-free client deliverable and invoice listings into Agency
  Engagement. Pay rails, download URLs and foreign or expired records
  stay off the listing. Host GraphQL, File Gate and flood stay on the
  adapter. Record types stay unregistered.
- Port remaining Slice 4 host tests as storage-free Agency policies:
  instruction-source capability, membership audit minimization, private
  time command boundaries, public statement lines, and a lineage map that
  names identity-preserving copy and refuses persist while engagement
  types stay unregistered.
- Port storage-free time input, commercial-account projection and
  client-membership policy into Agency Engagement. Tracker identifiers
  stay off time input. The commercial allowlist stays three scalars.
  Membership grants visitor roles only, refuses privileged accounts
  without renaming the deny to not_found, and never revokes a visitor
  role. Record types stay unregistered.
- Add storage-free refuse and retry contracts for remaining Slice 3 CRM
  kernel tests: instruction release, pipeline stage order, intake drafts
  and inquiry review. Webform, Jira, HTTP and Views stay host. Drupal.org
  issue 3637788.
- Record draft release-prep notes for the next Agency pre-release after
  1.0.0-alpha7. The notes list merge order, new types, schema, the
  upgrade path and host caller swaps. They do not tag or bump the pin.
- Pin generic contact source fields to typed email, telephone and
  address. Host CRM entity classes and mailbox-equivalence helpers stay
  on the webcms host.
- Port generic signed-document terminate and envelope-collision deny
  proofs. Host Field Guard, Drupal roles, GraphQL and SQL mapping
  storage stay on the webcms host.
- Port generic staff-invitation deny proofs from the host test-parity
  scan. Host catalogs, mail, onboard UI and tenant config stay on the
  webcms host. Exact duplicates of existing Agency invitation tests are
  not copied.
- Prove uninstalling campaign, expense or agreement leaves the other
  Slice 5 domains and workforce intact, and does not register
  credential, availability or roster.
- Prove unimplemented Slice 5 transitions stay closed: launch refuses an
  already-active campaign, and pause, complete, later expense states and
  agreement writes have no registered action.
- Record the Slice 5 transfer and legacy inventory. Campaign, expense and
  agreement storage need a newer Agency pre-release; the host pin stays
  alpha7. Credential, availability and roster stay operator-blocked.
- Prove credential, availability and roster stay unregistered: no
  submodules, no service definitions and no roster action.
- Prove credential, availability and roster stay unregistered at
  runtime when campaign, expense, agreement and workforce are enabled.
- Prove production routing, permissions, info, install and module
  files omit credential, availability and roster ids. Ontology YAML
  may still name those types as proposed.
- Register deny-by-default agreement storage. Enabling the module creates
  no agreements and grants no engagement or roster authority. Ontology
  transitions remain empty; this registration does not invent a write
  action.
- Register deny-by-default campaign storage and the launchCampaign action,
  with required audit, replay and timeout proofs. Enabling the module
  creates no campaigns and grants no relationship or roster authority.
- Register deny-by-default expense storage and the recordExpense action,
  with required audit, replay and timeout proofs. Enabling the module
  creates no expenses and grants no assignment or roster authority.
- Document the unresolved Slice 5 placement questions for credentials,
  availability and roster. The note is proposed design, not storage or
  authority.

### Changed
- Record S2 GraphQL projection and client-access ceremony tests as
  host-stays. Generic inspect, expiry, replay and own-profile denials
  already live in Agency staff invitation and profile-reader proofs.
- Record S4 GraphQL commercial-feed tests and host CRM/time ceremony as
  staying on the webcms host. Generic time input, account projection and
  membership policy already have open product pull requests.

### Fixed
- Sampled reconciliation reports `identity_drift` when source, target or
  lineage UUIDs or current revision ids diverge, instead of skipping those
  identity fields in the content digest loop and returning a clean comparison.
- Report a missing agency name with `RequirementSeverity` on Drupal 11.2+ and
  severity `2` on Drupal 10.6, avoiding the Drupal 12-removed
  `REQUIREMENT_ERROR` constant. Associative database fetches keep a Drupal 10
  PDO fallback on the same line as `FetchAs` so Upgrade Status does not treat
  it as a Drupal 12 fetch-mode use.
- Refuse or ignore non-text inquiry, business and ticket submission
  values instead of casting them to text. Bound the ticket summary to
  single-line text of 200 characters. Mark private-search query text and
  filter criteria sensitive so they stay out of exception backtraces.
  Require operating-seat owners to be a list of positive integer
  identifiers. Drupal.org issues 3637788 and 3637789.
- Keep a closed discovery summary viewing deadline when ownership is
  reassigned. Later commands must not remeasure the window from a new
  clock read.

### Tests
- Prove Discovery deny paths: missing and unrelated records share one refusal,
  identity and entitlement are revalidated on every read, and coordinator
  commands require both explicit permission and assignment. GitHub CI requires
  those cases by name.
- Prove slice 3 deny, replay and timeout: uncertain intake retries the
  original dispatch key, a new key for a bound digest is not_found,
  commercial and intake actions leave the other domain's authority
  absent, foreign and missing records share Discovery not_found, hatch
  tokens use missing_tenant_claim, and contact policy is allow or
  not_found without an entity payload. Entity types stay unregistered.
  GitHub CI requires those nine cases by name.
- Prove Slice 4 engagement deny paths before expand: foreign-tenant
  objects share the Discovery not_found body, hatch missing-tenant stays
  distinct, engagement writes mint no Discovery or CRM authority, foreign
  entry submit keeps the host time door, statements do not call the
  payment engine, an administrator flag is not a bypass, and a consumed or
  expired key issues no second financial claim. GitHub CI requires those
  cases by name.

## [1.0.0-alpha7] - 2026-11-18

### Added
- A value-based post-cutover writer commits local entity mutations, qualified typed before/after histories and required evidence intents under the current Agency authority generation. Hosts must mark every stored target property and verify equivalent journal access, recovery and retention. Stable operation IDs recover scalar receipts without repeating committed mutations. Existing unqualified journal rows keep their recorded format. Nonempty rollback remains unavailable.
- Qualified equal-layout migration copiers can replay post-cutover creates,
  updates and deletes in journal order. Replay verifies the whole domain and
  commits authority, provenance, tombstones and a retryable handover receipt in
  one transaction. Hosts supply the reviewed compatibility and writer fence.
- Hosts can explicitly enroll local rollback participants for additional domain
  resources. Qualified rollback verifies and seals their receipts in the same
  transaction as entity replay and the authority handover.
- Clarify the combined release scope: the earlier implementation-stage notes below
  retain the limitations recorded when each component was introduced. Qualified
  nonempty rollback is now available for reviewed copiers under a verified writer
  fence, including the required journal and resource disposition checks. Recruiting
  close deadlines apply only to published open postings. The commercial, intake and
  engagement modules remain refusing scaffolds; their earlier design-gate notes do
  not describe runtime activation or completed migration.

  Add internal contact migration preflight for reviewed person and organization
  classifications. Preserve stored history and claims in reversible in-memory
  projections and refuse collisions in either target population.

  Qualify issued statement snapshots and challenge receipts in a read-only
  preflight with source-scoped replay checks, exact inverse rows and historical
  approval and client ownership evidence.
- Add revision-bound personnel evidence file qualification and inverse preflight with ordered file item preservation. Hosts verify access, protected file identity and existing grant inventory.
- Add internal signed-document qualification for verified retries, append
  intent and preservation of existing attachment and mapping records.
- Register internal workforce entity types for profile evidence, staff onboard
  submissions, workforce relationships and workforce entitlements. Access
  denies by default. Invitation storage stays a digest-keyed port.
- Add a default-denying workforce profile reader with verified identity and
  entitlement checks, uniform identity refusals and signed Audit Chain evidence.
- Host adapters load Agency-side rows through an authority-gated reader.
  At legacy, shadow or removed, or when a domain is unregistered, the load
  is refused with the recorded state as the reason and a minimized outbox
  intent. Entity API loads remain ungated.
- Register career posting and application entity types in an
  `agency_recruiting` submodule. Storage is deny-by-default and ID-preserving.
  Published postings require a future close date. No routes, copiers or
  recruiting authority ship in this change. GitHub CI runs the recruiting
  kernel tests on the 11.x lanes.
- Register workforce and recruiting migration-authority domains at legacy on
  install and on existing sites. Already recorded domain rows and their states
  are left unchanged. Slice 2 proving tests cover unmapped-property refusal,
  legacy-authority reads, and identity-preserving File Gate UUID copy.
  An unmapped-marking stop records a minimized outbox intent so the refused
  write leaves an Audit Chain trace. Migration docs record that install and
  update 10003 seed those two rows.
- Add tenant-neutral `agency_commercial` and `agency_intake` scaffolding with
  refusing ports. No entity types, copiers or authority rows. Slice 3 G1 remains
  open.
- Add an `agency_engagement` submodule with refusing engagement,
  assignment, time-submission and statement-snapshot ports and a
  storage-free review-path policy. No entity types are registered.
  Slice 4 G1 remains open.

### Changed
- Move the reviewed Externalauth binding reference from 2.0.13 to 2.0.15. Writer hashes are unchanged; the fingerprint digest changes because the version string is part of it. Unreviewed Composer references and mismatched writer bytes still fail closed.
- Record minimized, signed workforce invitation lifecycle evidence. Provide a separate application acceptance boundary that returns the same refusal for used and expired invitations.

### Fixed
- Preserve typed values in stored map fields when capturing and reconstructing
  revision history. Require a new snapshot format for layouts containing maps.
  Apply the same preservation to persisted copy, merge and overwrite. Journal
  qualification requires explicitly covered properties and refuses dynamic maps.
  Verify native shared map storage against the hydrated current row and every
  revision and translation. Refuse maps whose raw shape changes during hydration
  and layouts with dedicated map storage. Map writes require target storage on
  the writer's transaction connection. Shared map overwrites verify current and
  revision values before committing.
- Added a validated revision snapshot and atomic history merge helper that preserves
  target-only revisions, original metadata and translations, and exact default
  selection. Conflicting identities and revision IDs refuse. Nonempty rollback
  remains unqualified pending operation evidence and integrated replay.
- Refuse backup restoration requests before migration status, registration,
  transition or journal replay, with minimized durable refusal evidence.
- Restore Drush service discovery and typed authority command options.
- Apply the recruiting close deadline only to published open postings, so paused and filled postings can stay visible with a missing or elapsed deadline.

## [1.0.0-alpha6] - 2026-11-12

### Added
- A transaction-bound legacy writer API checks and locks the current authority generation on the caller's database connection. It refuses unregistered or promoted domains without granting authority-administration permission or claiming complete host writer coverage.
- An optional workforce invitation module provides transaction-bound issuance and acceptance, scoped recovery and required evidence delivery through bounded cron. Host storage, provisioning, policy and writer-boundary adapters default to refusal. Synthetic integration proofs cover legacy bearer compatibility, local account/profile atomicity, concurrent acceptance, recovery expiry and signed evidence retry.

### Changed
- Clarify the staff onboarding extraction contract: preserve anonymous single-use
  invitations, existing bearer hashes and expiry, and atomic account/profile creation.
  Separate this ceremony from authenticated Discovery and defer storage cutover
  until writer exclusion, reconciliation and rollback are qualified.

  Remove internal tracker references and dated host rollout windows from transfer
  guidance and archived release entries, preserving release headings and behavior
  descriptions. Clarify that CRM and time rollback must fence writers, replay and
  reconcile before restoring authority.

### Fixed
- Migration copy, rollback replay and reconciliation now include all current field
  items, stored item properties and translations. Incompatible field layouts
  refuse instead of silently dropping data. Reference checks inspect every delta
  and language independently of the canonical JSON encoding. Full revision history
  preservation remains separate work.
- Preserve complete revision and translation history during identity-preserving copy, including pending revisions and current default selection. Verify replay against versioned lineage manifests and refuse incomplete earlier copies.
- Migration authority now uses versioned operational SQL rows instead of cached,
  importable configuration. Competing changes serialize and reread their state;
  authority, events and evidence commit together. Upgrade 10002 preserves existing
  recorded states once. Authoritative transitions and rollback fail closed until
  the host supplies verified source/target writer coverage. Executing rollback
  acquires that boundary before its pending-write snapshot. Older code that reads
  the retained authority configuration must not operate on upgraded domains.
- Require complete source, target and lineage inventories for full reconciliation, detect count and identity-set mismatches, and identify explicit samples as limited comparisons that cannot qualify a full transfer.
- Refuse unqualified legacy rollback journals and ambiguous or undeclared domain copiers. Verify all pending identities before effects, and permit a concrete empty-journal return only when every declared domain copier passes full reconciliation under the writer fence.
- Validate rollback authority permission, domain, state and reason before
  previewing or replaying writes. Refused requests now leave legacy records,
  replay markers and authority evidence unchanged.
- Commit each migration batch's copies, lineage, resume progress and evidence
  intent together. Failed batches now roll back without losing evidence or
  miscounting copies when the run resumes.
- Routine module uninstall now refuses while migration or invitation recovery and evidence tables contain records, or their storage cannot be verified. Empty installations remain removable. No automatic purge bypasses retention or recovery review.

## [1.0.0-alpha5] - 2026-11-12

### Fixed
- Use Drupal's `FetchAs` enum for invitation delivery listing on Drupal 11.2+,
  keeping the Drupal 10 PDO fetch mode so listing rows stay associative arrays.

## [1.0.0-alpha4] - 2026-11-06

### Added
- Add a CI and PHPUnit check that package code, configuration and shipped defaults stay free of tenant-specific strings, with an allowlist for declared legacy-compat keys.

### Changed
- Use independent changelog fragments for pull requests and the shared validator for lossless release preparation.

  Keep the Discovery concurrency CI worker compatible with Audit Chain's dedicated stream logger dependency.
- Ready the Slice 2 workforce transfer design for operator gate G1: career
  postings and the résumé/application workflow move to Agency, every S2
  source maps to an `agency_*` type, copier plugin and Field Guard
  marking, with identity-preservation conditions listed per entity. Ontology
  draft v0.1.1 adds a recruiting relationship kind, a proposed
  `agency_recruiting` boundary, and proposed application, posting,
  profile-evidence, staff-invitation and staff-onboard types.
  `chronicle_personnel` copies onto `agency_person` and
  `agency_profile_evidence`. Career-upload tokens, résumé scan jobs and
  claim-scoped access are File Gate carry-over; geo handlers are host-stay;
  client profile bundles are host-stay with fail-closed collision
  preflight. Staff and recruiting writes use their own evidence shapes.
  Slice 2 record types are not registered.

  See the [workforce transfer design](docs/WORKFORCE_TRANSFER.md).

### Fixed
- `agency_host` throttles forced JWKS refetches for an unknown `kid` to a
  configurable per-issuer interval (default 60 seconds). The last forced
  refresh is stored in the existing JWKS cache bin and serialized with a lock
  so concurrent requests cannot each trigger discovery. One refresh after the
  window still picks up a rotated key. See
  [GitHub #31](https://github.com/Wilkes-Liberty/agency/issues/31).

### Docs
- Propose the Slice 3 CRM and intake transfer design, including the Slice 1
  contact-lookup port that must leave `chronicle_agency` before Discovery
  authority can reach `removed`.
- Propose the Slice 4 engagement, time, client-membership and commercial-feed transfer. The design applies identity preservation per source type and adds no record types.

### Documentation
- Record the Externalauth 2.0.15 binding-writer review and pin fingerprint behavior on the reviewed 2.0.13 release without changing the digest. Deny-path tests execute the unreviewed-reference, writer-hash and schema-floor throws.

## [1.0.0-alpha3] - 2026-10-18

Prepared prerelease; publication requires maintainer approval. See the
[draft release notes](docs/RELEASE_NOTES_1.0.0-alpha3.md).

### Changed

- AGENTS.md: PR and issue text is written for the reviewing operator; agent rules are not restated there.

- README and the Discovery contract describe the authorized retention removal
  service, retention-start semantics for withdrawn and closed records, and host
  responsibilities for scheduling, message custody and backup restoration.

### Added

- `agency_host` generic Discovery host adapter: identity history, private
  transport, coordinator console, invitation custody, evidence maintenance,
  and `drush agency:readiness`. Tenant values stay with the installing site.
  Enabling the module copies former `chronicle_agency` tables, config, state,
  key/value collections and queue items without dropping the source. Qualified
  binding fingerprints keep HMAC `chronicle-agency-history-key-v1` and the
  digest schema slot keyed `chronicle_agency`. Contact policy and delivery
  audit are replaceable ports. Historical `paladin_issuer` / `paladin_audience`
  token keys remain readable so already-qualified coverage does not change.
  Installing hosts can require `^1.0.0-alpha3`.

- Draft ontology contract v0.1.0: tenant-neutral object, link and action
  types with machine-readable YAML, JSON Schemas and failing-fixture
  contract tests. Discovery storage stays the implemented subset. See
  [GitHub #25](https://github.com/Wilkes-Liberty/agency/pull/25).

- `agency_migrate` identity-preserving copy, lineage, property markings,
  reconciliation and reversible authority (`legacy` → `shadow` → `agency`
  → `removed`). Host adapters supply copier plugins; this package ships a
  synthetic plugin for kernel proofs only. See
  [GitHub #27](https://github.com/Wilkes-Liberty/agency/pull/27).

- Slice 2 workforce transfer design and unregistered Staff command, read
  and host-adapter scaffolding, with value-object validation tests.
  Authority ids match the migrate register. Expand, service registration
  and schema wait on design gate G1. See
  [GitHub #26](https://github.com/Wilkes-Liberty/agency/pull/26).

- Interrupted-batch and withdrawn-terminal retention controls. An earlier
  committed removal stays removed when a later item rolls back; the same
  current policy and recorded terminal time apply after Stop. GitHub CI now
  requires these concurrent retention cases to execute. See
  [issue 3630743](https://www.drupal.org/project/agency/issues/3630743).

- Discovery verification for identical missing and unrelated refusals, stored
  summary-window expiry, and an interrupted evidence drain that retains one
  pending intent. Drupal.org PHPUnit runs the `agency` group so MySQL lanes do
  not execute the explicit PostgreSQL host-qualification test. CSpell uses a
  project dictionary, and COPYING is ignored as GPL boilerplate. See
  [issue 3629756](https://www.drupal.org/project/agency/issues/3629756).

## [1.0.0-alpha2] - 2026-10-14

Prepared prerelease; publication requires maintainer approval. See the
[draft release notes](docs/RELEASE_NOTES_1.0.0-alpha2.md).

### Fixed

- Finish failed Discovery transaction callbacks before recording an observation
  in a new transaction. A successful observation must not make failed business
  work appear committed to its callbacks.

- Acquire the Discovery writer lock before the first ordinary read. A writer
  waiting under MySQL repeatable-read isolation must see its predecessor's
  committed changes when checking records and shared references.

### Added

- Explicitly authorized removal of one expired Discovery context, including
  its revisions, invitations and entitlements. Execution rechecks a bounded
  prepared plan, preserves shared records and denied bindings, and records
  removal evidence and its retry receipt in the same transaction. This internal
  service does not schedule deletion or remove host-owned stores. See
  [issue 3630743](https://www.drupal.org/project/agency/issues/3630743).

- Internal retention policy guard for the default SQL configuration backend.
  It locks and verifies current policy, refuses stale cached data, and disables
  only retention maintenance when the storage wiring is unsupported. It does
  not delete records. See [issue 3630743](https://www.drupal.org/project/agency/issues/3630743).

- Restricted, read-only retention preview for closed and withdrawn Discovery
  records. Pages use the current policy and recorded terminal time; missing
  history is held for review. This preview does not remove records or schedule
  retention enforcement. See [issue 3630743](https://www.drupal.org/project/agency/issues/3630743).

## [1.0.0-alpha1]

Initial prerelease candidate. Publication is pending maintainer approval. The
package supplies Discovery domain services; a separately qualified host provides
authentication, private transport, screens and any approved message delivery.

### Fixed

- Bind invitation preparation retries to the freshly verified exact intended
  principal without changing the idempotency key. Recheck contact permission and
  stored identity binding before replay; refuse substituted, unavailable or
  rebound identities. Earlier unbound preparation receipts fail closed and
  require reconciliation without creating a replacement intent.

### Added

- Minimized evidence delivery health with durable attempts, safe failure timing,
  oldest-undelivered age and a caller-configured alert threshold. An additive
  storage update preserves existing evidence and delivery state.

- Invitation-only Discovery domain services, five internal content entities,
  revisioned state, scoped workspace and expiring summary reads, and explicit
  host identity/eligibility integration.
- Durable required evidence, denial intent, idempotency and transactional drain
  through Audit Chain's public keyed logger; no notification delivery.
- Failure-first domain checks for authorization, recovery, rollback, calendar
  policy, independent database writers and nested summary savepoints.

- Manual GitHub-to-DrupalCode synchronization guidance with explicit commit and
  tag review, ancestry checks, SSH authentication and publication boundaries.

- Product direction, integration principles, architecture, development and
  contributor guidance.
- GitHub supported-core functional checks, package/coding standards and shared
  attribution verification.
- PHPStan analysis on the GitHub development primary.
- A PostgreSQL 16 functional lane beside the MySQL 8.0 lanes, including
  independent-connection domain transaction and evidence-drain checks.
- Tenant policy fields for the retained-information statement and fallback
  contact route.
- Field Guard as the shared explicit-permission dependency for Agency Staff.
- Repository editor settings, review ownership and contribution templates.

### Changed

- Supported-core jobs run on the GitHub-hosted Ubuntu 24.04 image and start its
  preinstalled MySQL 8.0 and PostgreSQL 16 servers.

### Corrected

- Fallback support routes use the same typed contact shape as owner contacts.
  Coordinator reads stop projecting a pause note after the relationship resumes.

- Discovery consent leaves a dated agency handoff with participant Stop and
  coordinator next-action/close support. Replies preserve existing agency
  promises; read models expose current policy facts, reply choices, owner-only
  action modes and appropriately scoped participant notes.
- Invitation inspection supplies a tenant support route and an active inviter
  display name without exposing an owner's contact details.

- Composer's description identifies the package as a foundation.

- Duration validation describes its supported format and rejects a trailing newline.
- The Agency Staff module listing describes the current capability shell.

- The translatable configuration test fixture declares its language code.
- The PHP floor is 8.2, and the Drupal 10.6 compatibility leg exercises that
  floor.
- Policy periods require ISO 8601 durations; unknown policy keys and malformed
  close reasons fail typed-configuration validation.
- Drupal 11.3 and later expose the agency-name requirement through the status
  report's class-based hook while Drupal 10.6 retains its supported legacy hook.
- The functional-test server uses absolute document-root and router paths so
  requests remain routable throughout the installed-host suite.
- Security advisory coverage guidance distinguishes opted-in covered releases
  from development and uncovered releases.

### Package foundation

- Initial `agency` and `agency_staff` package structure.
- Tenant configuration schema for the agency display name and operating-policy
  keys, without tenant values or policy periods in package defaults.
- A runtime requirements error when the agency display name is missing.
- Drupal.org GitLab CI, coding-standard, and static-analysis configuration.
