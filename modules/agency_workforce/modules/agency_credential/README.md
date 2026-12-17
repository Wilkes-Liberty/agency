# Agency Credential

This module stores credential claims and append-only verification
decisions, and registers the five credential actions. Enabling it creates
no claims, kind terms, routes, forms or menu links. It grants no
readiness, assignment, roster or access authority.

Verification is not readiness and not access. A later readiness check
reads `currentVerification()`; it is not implemented here.

## Record types

| Ontology row | Machine name | Lifecycle field | Values |
| --- | --- | --- | --- |
| Credential | `agency_credential` (revisionable) | `status` | `submitted`, `superseded`, `expired` |
| CredentialVerification | `agency_credential_verification` (append-only) | `decision` | `verified`, `rejected` |

Lifecycle values are closed list fields. Only the actions below change
them; each action declares its from and to states and checks them inside
its transaction. Views and filters can use the list fields directly.

Entity access is denied by default, including for user 1, and
access-checked queries return no rows. Storage refuses deletes, refuses a
claim edit that is not a new revision, and refuses any edit of a
verification decision. Every claim revision records its author and time.

A claim stores a File Gate object reference and a version digest of the
evidence, never file bytes, data URIs or URLs. A clearance is recorded
only as `authoritative_reference`, a reference to the authoritative
system's answer; clearance documents are never uploaded. Each claim
carries exactly one of the two references.

## Credential kind vocabulary

`kind` references a term in the `agency_credential_kind` taxonomy
vocabulary. The module ships the vocabulary as optional configuration and
no terms; each site adds its own kinds. Only published terms of that
vocabulary are accepted.

The vocabulary carries one shipped boolean field,
`agency_authoritative_only` (default off). Turn it on for kinds such as
clearances: submit and renew then refuse a File Gate evidence reference
for that kind with `authoritative_reference_required`, and the claim must
name the authoritative system's answer instead.

## Actions

All actions run in `agency_credential.commands`. Each refuses a
caller-supplied `tenant`, unknown fields, a passed `not_after` deadline
and a malformed idempotency key before any read. The same account, key
and payload returns the original receipt; a changed payload on a reused
key is refused. The write and its minimized evidence commit in one
transaction.

| Action | Authority | Result |
| --- | --- | --- |
| `submitCredential` | Entitled principal, own person only | New `submitted` claim. |
| `renewCredential` | Entitled principal, own claims only | New claim with `supersedes_uuid`. A submitted predecessor becomes `superseded` in a new revision; an expired one stays `expired`. |
| `verifyCredential` | `verify agency credentials` | Appends a `verified` decision. |
| `rejectCredential` | `verify agency credentials` | Appends a `rejected` decision. |
| `expireCredential` | `expire agency credentials` | `submitted` to `expired` in a new revision, only after `valid_until`. |

The ontology uses the same permission names. User 1 and administrator
roles do not satisfy them; the grant must be explicit.

Submission criterion for submit and renew:

- `kind_allows_evidence_form`: a kind flagged authoritative-only takes an
  authoritative reference, never a File Gate evidence reference. Refusal:
  `authoritative_reference_required`.

Renewing an expired claim creates a successor linked by `supersedes_uuid`.
The expired claim keeps its terminal state; it is not transitioned.

Submission criteria for verify and reject:

- `verifier_is_not_submitter`: the verifier is neither the submitting
  account nor bound to the claim's person. Refusal: `self_verification_denied`.
- `evidence_digest_matches_current_claim`: the digest ruled on equals the
  claim's evidence digest, and the claim was not replaced by a renewal.
  Refusal: `evidence_digest_stale`.

Only one claim per person and kind is current. A second submission of the
same kind is refused as `conflict`; use renewal. A per-person-and-kind
fence row serializes writers, so a writer whose claim was replaced after
it read the claim is refused as `conflict`.

Evidence metadata is limited to event id, entity type, entity id,
revision id, operation, actor hash, state and effective time. Kinds,
issuers, scopes, references, digests and person ids are not in evidence.

Refusal reasons: `forbidden`, `invalid`, `timeout`, `not_found`,
`collision`, `conflict`, `self_verification_denied`,
`evidence_digest_stale`, `authoritative_reference_required`, `failed`.

## Retention guarantee

Claims and decisions cannot be deleted through the Entity API, including
by user 1. The base `agency` uninstall validator refuses to uninstall
this module while it holds any claim, decision, idempotency receipt or
evidence intent: "Agency recovery or evidence records must be retained".
This is intended: credential history is kept. An empty install
uninstalls normally.

## Entitled principal

Submit and renew resolve the caller's person through the shared
`agency.person_binding` service (`PersonBindingInterface::currentPerson()`
in the base module). The package default refuses every principal. With
`agency_staff` installed it resolves the host identity's exact, active
Discovery principal binding to an existing person. Request parameters and
roles cannot supply it.

## currentVerification

`agency_credential.reads` computes, on each call, the state of a person's
current claim for a kind: `unknown`, `pending`, `not_yet_valid`,
`verified`, `rejected` or `expired`. Only decisions on the claim's current
evidence digest count; the latest effective decision wins. A claim past
`valid_until` reads `expired` before `expireCredential` runs. The result
contains ids and dates only, not issuer, scope or evidence references.
The read has no route and makes no access decision; callers enforce their
own audience.

`currentVerification($person, $kind, TRUE)` is the locked form, used by
assignment acceptance inside its transaction. It locks the person and
kind fence row, the claims and the decisions it reads, and reads them
with locking reads. A verify, reject, renew or expire for that person and
kind moves the same fence row, so it either commits before the read and
is seen, or waits until the acceptance commits. Outside a transaction the
locked form throws `LogicException`.

## Authority

| Domain | Authority | Source today | Import | Switch-over |
| --- | --- | --- | --- | --- |
| Credentials | Agency | none | none | none |

## Limitations

- The File Gate reference is validated in form only. This module does not
  call File Gate to confirm the object exists or that the submitter may
  disclose it.
- Outbox rows are drained by `MinimizedOutbox::drain()` on `agency_credential.outbox`; no cron or
  queue worker is registered, matching the other Agency outboxes.
- No admin listing ships. Records are denied to generic entity access.

See the [capability plan](../../../../docs/CAPABILITY_PLAN.md) for the
shared File Gate, Field Guard and Audit Chain integration conditions.
