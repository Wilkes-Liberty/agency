# Agency Roster

Stores roster participation and the four roster actions. Enabling the module
creates no participation and grants no access, assignment or entitlement. It
adds no route, form or menu item.

## Model

- `agency_roster_participation` is one person's continuing participation
  between engagements. It is revisionable and internal; generic entity access
  denies view, create, update and delete for every account, including user 1.
- `status` is a list field limited to the ontology states `active`, `paused`
  and `departed`. `departed` is terminal. Only the actions below change it.
- Every transition appends a revision. A revision records the state, the
  acting coordinator (`revision_user`), the free-text reason
  (`revision_log_message`, confidential), an optional reason code and the date
  the transition took effect (`effective_from`). Departure also sets
  `effective_until`. Saving a stored participation without a new revision is
  refused, so history cannot be overwritten in place.
- There is no roster container. The roster is a read over active
  participation: `agency_roster.reads` `activeRoster()`.
- At most one non-departed participation exists per person. A person who
  departed may join again as a new participation.

## Actions

Service `agency_roster.actions`. Every action requires the explicit
`coordinate agency roster` permission on a fresh, active account; user 1 is
refused without it. Each action takes an idempotency key: a replay with the
same payload returns the original receipt; a different payload is refused.
Each action queues minimized Audit Chain evidence in the same transaction as
the write. If evidence cannot be queued, nothing is written.

| Action | From | To | Notes |
| --- | --- | --- | --- |
| `joinRoster` | none | active | Requires an approved relationship for the person. |
| `pauseParticipation` | active | paused | Changes no access or entitlement. |
| `resumeParticipation` | paused | active | Changes no access or entitlement. |
| `departRoster` | active, paused | departed | Queues an `offboardingHandoff` intent. |

Transitions name the revision the caller saw (`revision_id`). A transition on
an older revision is refused as `stale`, so two coordinators acting at once
cannot both apply.

### Join criterion

The ontology criterion is an approved workforce relationship or a current
personnel arrangement. Today the evidence is Discovery: a relationship for
the person in state `moved_forward` whose entitlement is `active`. Roster
reads those records through entity storage and never changes them. Personnel
arrangements are not implemented yet, so that alternative cannot satisfy the
criterion until `agency_personnel` ships.

Refusal reasons: `forbidden`, `invalid`, `timeout`, `not_found`,
`collision`, `stale`, `invalid_state`,
`no_approved_relationship_or_arrangement` and `failed`.

### Later suspension or revocation

Joining needs the active entitlement. A later suspension or revocation of
that entitlement does not remove the participation or write a revision.
`agency_roster.reads` `activeRoster()` returns `access_suspended: TRUE`
for such a row. The flag is computed from Discovery records on each read
and never stored; it clears when the entitlement is active again.

### Departure

Departure ends the participation and queues an offboarding handoff intent in
the outbox. It does not offboard anyone, revoke access, or close time,
expenses or assignments; those stay open with their owners.

## Uninstall

The base `agency` uninstall validator refuses to uninstall this module
while it holds any record, history row, idempotency receipt or evidence
intent: "Agency recovery or evidence records must be retained". An empty
install uninstalls normally.

## Reason codes

The module ships the `agency_roster_transition_reason` taxonomy vocabulary as
optional configuration, with no terms. Each installation adds its own terms.
An action may pass `reason_code` (a term id from that vocabulary); a term
from any other vocabulary is refused. The free-text reason is always
required.

## Evidence

Outbox rows carry only `event_id`, `entity_type`, `entity_uuid`,
`revision_id`, `operation`, `actor_hash`, `state` and `effective_at`. They
never carry the reason, the person or contact data. The base
`MinimizedOutbox::drain()` on `agency_roster.outbox`
delivers queued rows through Audit Chain after the domain transaction commits.

## Capability planning

See the [capability plan](../../../../docs/CAPABILITY_PLAN.md) for shared
File Gate, Field Guard and Audit Chain integration acceptance.
