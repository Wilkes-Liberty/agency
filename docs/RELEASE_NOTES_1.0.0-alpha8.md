# Agency 1.0.0-alpha8 — release preparation

Status: **prepared, not tagged**. This commit compiles the post-alpha7
changelog and describes the candidate package. It does not establish a
published release, an installed host version or authority cutover.

Inventory date: 2026-11-30. Source baseline: `origin/1.x` at
`19db018bf388c5fd93db0012f82d26cab2f37e8a`, 186 commits after
`1.0.0-alpha7` (`37e051dbc96252262860f04fd46f544d92798c6a`).
All pull requests listed below are incorporated in that baseline.
There is no remaining merge stack in this inventory.

## Included changes since alpha7

Pull numbers refer to the Agency GitHub repository. The complete release
archive is [CHANGELOG.md](../CHANGELOG.md). Its 44 consumed fragments
retain their implementation-time wording; references there to open pull
requests, unregistered commercial types or an unchanged host pin describe
those earlier changes. The package inventory below describes this candidate.

### Foundation and Discovery

- #80: compatible missing-name requirement reporting.
- #81: sampled UUID and revision identity-drift detection.
- #82: Discovery permission and assignment denial proofs.
- #125: retain the original closed summary deadline after owner recovery.

### Commercial and intake (Slice 3)

- #89 and #121: denial, replay, timeout, instruction-release,
  pipeline-stage, intake-draft and inquiry-review contracts.
- #93: conservative contact-email keys and mailbox classification.
- #97: opportunity, activity and intake-submission entity storage,
  denied by default.
- #98 and #99: civil-time operating schedules and bounded draft receipts.
- #100: body-bound, time-limited intake proxy-signal verification.
- #101–#103: refusing commercial record, contact match, intake outbox,
  policy, queued-delivery and governed-tools ports.
- #107–#109: commercial vocabulary, tool payloads, private-search
  projections, inquiry validation and public submission mapping.
- #114–#119: bounded operating seats and lifecycle inputs, commercial
  route eligibility, ticket mapping, contact lookup, private search,
  seat isolation and account-issuance contracts.
- #128: reject non-text inquiry/submission values, constrain ticket
  summaries, hide search criteria from exception backtraces, and
  validate operating-seat owner lists.

### Engagement and time (Slice 4)

- #86: engagement denial, replay and timeout proofs.
- #95: time input, commercial-account projection and client-membership
  policy.
- #110: storage-free deliverable and invoice listings.
- #111: instruction-source policy, membership audit, time-command
  boundaries, public statement projection and engagement lineage map.

The package now contains the eight classes needed by downstream caller
adapters under `modules/agency_engagement/src/`:
`CommercialAccountProjection`, `InstructionSourcePolicy`,
`EngagementLineageMap`, `ClientDocumentListing`, `ClientMembershipPolicy`,
`PublicStatementProjection`, `TimeCommandPolicy` and `TimeInput`.
These classes are absent from alpha7. Their presence does not register
engagement entity types or transfer host storage authority.

### Additional domains (Slice 5)

- #83, #84 and #87: campaign, expense and agreement storage; campaign
  launch and expense recording actions. Agreement has no write action.
- #88 and #113: unresolved placement questions and transfer inventory.
- #112: unimplemented transitions remain closed.
- #122, #123 and #127: credential, availability and roster remain
  unregistered in definitions, runtime and production surfaces.
- #124: uninstalling one of these new modules preserves the other domains.

### Test ownership and release documentation

- #90, #91 and #104: portable staff-invitation, signed-document and
  contact-field proofs.
- #105 and #106: documented host ceremony boundaries for GraphQL,
  client access and commercial/time feeds.
- #120: initial release inventory, refreshed by this preparation.

## New and expanded submodules and types

alpha7 already shipped refusing `agency_commercial`, `agency_intake`
and `agency_engagement` scaffolds. The next tag expands those modules
and adds three Slice 5 modules that are already on `1.x`.

- `agency_campaign`: not in alpha7. Campaign entity; `launchCampaign`.
- `agency_expense`: not in alpha7. Expense entity; `recordExpense`.
- `agency_agreement`: not in alpha7. Agreement entity; no write action.
- `agency_commercial`: alpha7 refusing scaffold. `1.x` adds
  `agency_opportunity` and `agency_activity`, plus operating schedule
  and operating-draft receipts.
- `agency_intake`: alpha7 refusing scaffold. `1.x` adds
  `agency_intake_submission` and the intake proxy-signal verifier.
- `agency_engagement`: alpha7 refusing scaffold. Merged Slice 4 work
  still adds no engagement entity types.

Credential, Availability and Roster stay unregistered.

## Schema and update hooks

None of the Slice 3/4/5 modules above add `hook_update_N()`. Existing
alpha7 sites run the normal package replace and `updatedb`; they do not
gain a numbered update from these modules.

Schema that appears when a module is **enabled**:

- `agency_campaign`: `hook_schema` tables `agency_campaign_outbox` and
  `agency_campaign_intent`. Entity tables `agency_campaign` and
  `agency_campaign_revision`.
- `agency_expense`: `hook_schema` tables `agency_expense_outbox` and
  `agency_expense_intent`. Entity tables `agency_expense` and
  `agency_expense_revision`.
- `agency_agreement`: no extra schema. Entity tables
  `agency_agreement` and `agency_agreement_revision`.
- `agency_commercial`: no extra schema. Entity tables
  `agency_opportunity`, `agency_opportunity_revision`,
  `agency_activity`, `agency_activity_revision`.
- `agency_intake`: no extra schema. Entity tables
  `agency_intake_submission` and
  `agency_intake_submission_revision`.
- `agency_engagement`: empty `hook_schema()`. No entity tables in the
  merged Slice 4 work.

Enabling a module creates no business rows. Entity access stays denied
by default, including for user 1.

## Upgrade and host adoption

1. After the candidate is tagged and available to the host's Composer
   repository, require the exact `drupal/agency:1.0.0-alpha8` version and
   confirm the lock's source reference matches the tag.
2. Replace the package and run normal database updates. This range adds
   no numbered updates in the Slice 3/4/5 modules listed above.
3. Enable only modules included in a reviewed host adoption. Installing
   a previously disabled module installs its entity definitions. An
   already-enabled alpha7 scaffold needs a separately qualified entity
   definition update path; `updatedb` alone is not proof that new entity
   tables were installed. Do not uninstall a data-owning module to update it.
4. Verify caller autoloading, access refusals and retained host integration
   on the released lock. Installing the package alone does not replace
   callers or transfer authority.

Host adoption must preserve shared File Gate, Field Guard and Audit Chain
boundaries, identity/session handling, the payment engine, vendor delivery
adapters and statement rendering. Public GraphQL contracts and transport
remain host responsibilities. Storage-free policies can replace duplicate
host rules after the package pin advances; refusing ports do not replace a
working persistence or delivery adapter without its own qualified implementation.

Slice 5 activation, authority cutover and legacy-module retirement are
separate work. Credential, availability and roster remain unregistered.

## Verification and limits

The preparation compiles all 44 fragments into the dated
`1.0.0-alpha8` archive using the shared changelog compiler, preserving
older archives byte for byte. The compiler leaves an empty `Unreleased`
section for future changes, as in alpha7 preparation; the post-alpha7
work is in the alpha8 archive, not missing.

The existing CI matrix covers Drupal 10.6 / PHP 8.2, Drupal 11.3 / PHP 8.3
on MySQL and PostgreSQL 16, and Drupal 11.4 / PHP 8.4. Campaign, expense
and agreement kernel suites are skipped on the Drupal 10.6 lane; the
named unit proofs run there. The preparation PR's actual check results,
not this matrix declaration, establish candidate verification.

## Remaining product decisions

- Credential and availability placement: separate submodules, workforce,
  or a combined readiness module.
- Roster: new object, host projection, or deferred pending those choices.
- Expense permission alignment with the engagement ontology.
- Named actions for later expense and agreement transitions.

These decisions are not made by compiling a release. No tag, Drupal.org
publication, host pin bump or deployment is performed by this preparation.
