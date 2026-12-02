# Native pipeline commands

Status: ordinary Opportunity commands, Activity append/correction and stage
movement are implemented with explicit composition. No native pipeline writer
is enabled by default. Conversion and host caller transfer remain separate
work. See [activity commands](NATIVE_ACTIVITY_WRITES.md) and
[stage movement](NATIVE_STAGE_WRITES.md).

Finish the native Opportunity and Activity command path before changing host
callers. A registered storage type and a shared identity allocator do not supply
business authorization. Native writes need exact command-owned permits, current
tenant/actor/reference policy, protected transition and attribution invariants,
and required evidence on the same database connection.

The native model retains its own fields: owner ID/UUID, ordered discriminated
contact references, independent document references, external reference values,
and Activity kind plus epoch time. Adapter translation may preserve host form
contracts, but must not move the host entity provider into the package or infer
public Organization names from private contact values.

## Required failure cases before implementation

- Default and direct saves refuse outside the exact native command, including
  reentry from policy/evidence/storage callbacks. Migration restoration retains
  its separate explicitly qualified path.
- Missing, inactive or replaced actors/owners, foreign tenants and stale current
  revisions refuse. Current policy must authorize both original and new values.
- Opportunity create starts inbound. Ordinary edits cannot set stage, client,
  signed-document bindings or intake attribution. Stage moves and conversion
  remain controlled actions with their own evidence and activity requirements.
- Required opportunity title, source, contact-or-organization and next action
  retain commercial rules. Dates are validated by their actual UTC/calendar
  contract. Amount, currency and forecast data are never invented.
- Every ordered contact tuple resolves to the correct person/Organization root,
  tenant and UUID, passes its independent private policy, and is not a merge
  tombstone. Deltas and duplicate-reference behavior are explicit; no numeric
  contact ID alone identifies which root owns the relationship.
- Existing independent document/content bindings retain provider UUID and selected
  document revision ownership through all callbacks. Only selected identity
  columns are locked; provider payloads remain independently owned.
- Activity creation requires exactly one qualified opportunity/client parent,
  verified recorder identity and durable idempotency. Corrections preserve
  parent/recorder/request bindings and require an operator reason; agents cannot
  use ordinary correction to rewrite activity history.
- Failure of storage, evidence, required activity or caller transaction removes
  the command's rows/reservations/receipts together. A retry cannot duplicate an
  accepted activity or return a result from a different request payload.
- Post-save checks compare scalar, decimal, compound and ordered multivalue
  fields against actual locked base/revision/dedicated rows without load hooks.
  Callback changes and transaction replacement refuse; cleanup failure after
  commit must not turn a durable success into an apparent failed creation.

## Implementation order and boundaries

1. Add native pipeline write guards and ordinary Opportunity create/update,
   using the commercial-base transaction/storage helpers. Extend stored-value
   verification for real multivalue tables without weakening contact checks.
2. Add native Activity append/correction and receipt ownership, then compose
   stage movement and conversion through native commands and existing portable
   commercial policies.
3. Replace host provider/caller assumptions with explicit native adapters and
   qualify the actual forms, tools, intake and request workflows before changing
   authority. Preserve existing external route/service contracts.

Use installed Drupal workflows with synthetic policy/fence fixtures. Reuse
existing required CI and focused regressions; add no redundant CI jobs.
Qualified-source, released-package, host adoption and operational acceptance
remain separate evidence. This plan does not activate authority or enable a
production writer.

## Ordinary Opportunity composition

Install the exact `OpportunityRecords` instance as
`agency_commercial.pipeline_write_guard` only inside a qualified composition.
The default guard refuses saves for both native pipeline types. Shared identity
storage must already be explicitly enrolled on the same connection; the command
never grants authority or converts ordinary storage into an enrolled writer.

Provide current opportunity, root-reference and private-contact policy, owner
eligibility, metadata/provider-access validation and required transactional
evidence. Callbacks may not commit, perform external effects or mutate passed
records. The optional provider-type allowlist defaults empty; existing document
or originating-content bindings therefore refuse unless their provider type is
explicitly qualified on this database. Identity checks read only provider ID,
UUID and selected revision ownership, never document/content payloads. Metadata
policy runs again after evidence; SQL identity checks then invoke no provider
code. This does not authorize document access or attest its signed status.

`create()` begins at inbound. `update()` requires the selected current VID,
preserves controlled state/attribution/provider bindings and creates a new
revision. Contact order and duplicates are preserved. Scalar amounts from
existing records use exact decimal comparison without rounding. Post-save checks
cover the current record, its selected predecessor, referenced roots/components
and provider identities; they are not a general firewall against unrelated SQL.

The installed synthetic journey covers mixed person/Organization references,
separate private denial, stale writes, prior history and decimal preservation,
protected-hook mutation, provider UUID/revision mutation and transaction rollback.
Existing storage/access/upgrade fixtures explicitly install a test-only permit;
they do not establish command authorization or host acceptance.

Selected predecessor verification freezes both business values and numeric
identity before callbacks. An adapter retaining the predecessor object cannot
redirect verification to a different revision. Person commands likewise retain
a private predecessor snapshot and verify that revision after their callbacks.
This protects the selected prior revision, not arbitrary unrelated history.
