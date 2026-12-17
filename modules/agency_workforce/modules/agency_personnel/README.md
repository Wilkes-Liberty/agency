# Agency Personnel

This module stores personnel arrangements: the effective-dated facts of an
employment or consulting relationship with one person. It registers the
`proposeArrangement`, `amendArrangement`, `reviewArrangement` and
`endArrangement` actions. Enabling it creates no arrangements, routes,
forms, Views or menu links, and grants no access, roster or assignment
authority.

## Record type

| Ontology row | Machine name | States |
| --- | --- | --- |
| Arrangement | `agency_arrangement` | `draft`, `reviewed`, `ended` |

`status`, `kind` (`employee` or `consultant`) and
`classification_conclusion` are closed list fields. They are not taxonomy
vocabularies, because the actions depend on their values. This module
ships no vocabulary.

Arrangement is revisionable. Every action that changes it saves a new
revision with its author and time; earlier revisions are never edited.
Entity access is denied by default, including for user 1. Access-checked
entity queries return no rows. Writes go through the four actions only.

## Facts and sources

The effective-dated facts are `kind`, `effective_from`, `effective_until`,
`owner_uid` (accountable owner) and `agreement_uuid`. Every fact a
proposal or amendment records needs exactly one source in `sources`,
keyed by fact name:

| Source kind | Reference |
| --- | --- |
| `file_gate` | File Gate object UUID. Private evidence is never stored here. |
| `agreement` | Agency agreement UUID. |
| `correction` | The correction request this amendment applies. |
| `attested` | None. The revision author attests the fact. |

The module records File Gate references only and does not call File Gate.
A URL, data URI or inline body is refused.

## Actions

| Action | Grant | From | To |
| --- | --- | --- | --- |
| `proposeArrangement` | `coordinate agency personnel arrangements` | none | `draft` |
| `amendArrangement` | `coordinate agency personnel arrangements` | `draft`, `reviewed` | `draft` |
| `reviewArrangement` | `review agency personnel arrangements` | `draft` | `reviewed` |
| `endArrangement` | `coordinate agency personnel arrangements` | `draft`, `reviewed` | `ended` |

Both grants are explicit; user 1 does not satisfy them through the
administrator shortcut. Amend, review and end name the revision the
caller acted on and are refused as `stale` when another write has
superseded it.

- Proposing records no classification conclusion.
- Review records a conclusion by a named reviewer on the exact revision
  reviewed. The reviewer may not be the proposer or the author of the
  revision under review (`self_review_denied`). Nothing classifies
  automatically, and a conclusion changes no other fact.
- An amendment clears the earlier conclusion on the new revision; the
  earlier revision keeps it.
- Ending records the end date and its source. It changes no access and
  closes no open obligation. An ended arrangement accepts no further
  action (`invalid_state`).

Each action refuses a caller-supplied `tenant`, a passed `not_after`, a
malformed idempotency key and unknown fields before it writes. The same
account, action, record, key and payload returns the original receipt; a
drifted payload is refused.

## Corrections

`amendArrangement` resolves correction requests for arrangements. Cite
the correction with `correction: {uuid, outcome, reason}`:

- `applied` writes the amendment as a new revision and stores the
  correction UUID on it.
- `declined` requires a reason, changes no fact and writes no revision.

The correction must target this arrangement and still be submitted.
See [Corrections](../../../../docs/ONTOLOGY.md#corrections).

## Evidence

Each action inserts evidence into `agency_arrangement_outbox` in the same
transaction as the revision. Metadata is limited to event id, entity type,
entity UUID, revision id, operation, actor hash, state and effective time.
If the insert fails, the revision and the idempotency record roll back.
Delivery to Audit Chain uses `MinimizedOutbox::drain()` after commit.
Actions refuse with `unavailable` when Audit Chain is not installed.

## Capability planning

Payroll execution, identity provisioning and offboarding access changes
remain outside this module. See the
[capability plan](../../../../docs/CAPABILITY_PLAN.md).
