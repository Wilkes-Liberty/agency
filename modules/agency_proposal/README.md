# Agency Proposal

This module stores solicitations, their compliance requirements, response
drafts and submissions, and registers the five actions that write them.
Enabling it creates no records, routes, forms, Views or menu links. It
transmits nothing to an issuer or procurement portal.

## Record types

| Ontology type | Machine name | Storage | States |
| --- | --- | --- | --- |
| Solicitation | `agency_solicitation` | Revisionable | `open`, `pursuing`, `declined` |
| ComplianceRequirement | `agency_compliance_requirement` | Immutable rows of one solicitation revision | `recorded` |
| ProposalResponse | `agency_proposal_response` | Revisionable | `draft`, `submitted` |
| ProposalSubmission | `agency_proposal_submission` | Immutable | `submitted` |

States are closed `list_string` base fields. Only the actions below change
them; each action checks the current state inside its transaction. Storage
is append-only: a revisionable record changes only by a new revision, an
immutable record cannot be updated, and nothing can be deleted.

Entity access is denied by default for every account, including user 1.
Access-checked entity queries return no rows.

`response_addresses_requirement` is a local join table. Each row belongs to
one response revision and carries `covered`, `partial` or `not_covered`.

## Host vocabularies

The module ships two empty taxonomy vocabularies as optional configuration.
Terms are host configuration; the package ships none.

| Vocabulary | Used by |
| --- | --- |
| `agency_requirement_category` | Optional `category` of a compliance requirement |
| `agency_submission_channel` | Required `channel` of a submission |

## Actions

| Action | Permission | Writes |
| --- | --- | --- |
| `recordSolicitation` | `coordinate agency proposals` | Revision 1 (`open`) and its requirements |
| `amendSolicitation` | `coordinate agency proposals` | A revision with a new source digest, deadlines and a full new requirement set |
| `decideBid` | `coordinate agency proposals` | A revision with `pursue` or `decline` and a reason |
| `draftResponse` | `coordinate agency proposals` | A draft revision and its coverage rows |
| `submitResponse` | `approve agency proposals` | An immutable submission and the terminal response revision |

Both permissions are restricted and must be granted explicitly. User 1 does
not satisfy them through the administrator shortcut.

Every action refuses first: a caller-supplied `tenant`, unknown input keys,
a passed `not_after`, a malformed idempotency key, and a missing or
inactive grant. The same principal, key and payload returns the original
receipt; a changed payload on a reused key is refused. Required evidence
is written to the local outbox in the same transaction as the record. A
Queue API worker delivers it to Audit Chain on cron; evidence metadata is
limited to event id, entity type, entity UUID, revision id, operation,
actor hash, state and effective time.

### Amendments and the pinned revision

An amendment carries a new source document digest. The current amendment
revision is the earliest revision that carries the current digest. It is
derived on read, not stored. A bid decision appends a revision but keeps
the digest, so it does not supersede the requirements.

A response draft pins the current amendment revision. After an amendment,
submitting a response bound to the earlier revision is refused as `stale`.
A new draft revision re-bases it on the amended requirements.

### submitResponse

The reviewer names the exact response revision they approve. A newer draft
makes that approval `stale`. The submission criteria are checked in order:

| Criterion | Denial reason |
| --- | --- |
| `approver_is_not_author`: the reviewer is neither the response author nor the editor of the approved revision | `self_approval_denied` |
| `mandatory_requirements_covered`: every mandatory requirement of the pinned revision is `covered` | `mandatory_requirement_uncovered` |
| `before_deadline_or_reason_recorded`: the response deadline has not passed, or a `late_reason` is given | `deadline_passed_without_reason` |

The solicitation must be `pursuing`. The only adapter is a manual verified
receipt: the response was delivered outside Agency, and the reviewer
records the channel term and the File Gate reference of the receipt. The
submission time `submitted_at` is the time the receipt is recorded, and
the deadline criterion uses it. An optional `delivered_at` from the
receipt is stored beside it; a value later than the recorded time is
`invalid`. The submission stores the response revision id and a SHA-256 digest of that
revision's content reference, author, pinned solicitation revision and
coverage. A submitted response accepts no new draft and no second
submission.

Other refusal reasons are `forbidden`, `invalid`, `timeout`, `not_found`,
`conflict` (wrong state), `stale` (superseded revision) and `failed`.

## Uninstall

The base `agency` uninstall validator refuses to uninstall this module
while it holds any record, history row, idempotency receipt or evidence
intent: "Agency recovery or evidence records must be retained". An empty
install uninstalls normally.

## Not included

- Outgoing requests to vendors and partners. No type is defined.
- Portal or email transmission. Agency records a manual verified receipt.
- Public-sector rules. Deadlines and terms are record values or host
  configuration.
- Read APIs, routes and Views. Entity access denies every generic read.

## Authority

| Domain | Authority | Source today | Import | Switch-over |
| --- | --- | --- | --- | --- |
| Proposals | Agency | none | none | none |

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the wider
proposal scope that remains planned.
