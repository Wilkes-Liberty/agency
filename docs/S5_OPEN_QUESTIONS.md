# Slice 5 ontology decisions

Status: **decided; contract only**. The questions this page used to hold
are answered below. The answers are recorded in
[`ontology/ontology.yml`](../ontology/ontology.yml) and summarized in the
[ontology contract](ONTOLOGY.md).

Every type and action named here stays `proposed`. This page adds no
entity type, storage, service, route, permission or host adapter.
Storage and commands arrive in later changes, one capability at a time.

No tenant name, policy period, operating record or secret belongs in this
package. Verification, readiness, availability, assignment and access stay
separate concepts.

## Submission criteria

An action may list `submission_criteria`. Each criterion has an id, a
plain statement, the links it is evaluated over (or `input`) and a stable
`denial_reason`. A criterion is checked before the write and refuses the
action with its denial reason. The contract test refuses a criterion that
names an undeclared link or repeats an id within one action.

## 1. Credential and Availability placement

Chosen: isolated submodules under workforce
(`modules/agency_workforce/modules/agency_credential` and
`.../agency_availability`) with local permissions. Workforce invitation
and recovery do not carry these records, and no Slice 2 or Slice 4
permission is borrowed.

### Credential

- **Claim** (`agency_credential`): kind, issuer, scope, validity window,
  a File Gate evidence reference with a version digest, and a
  `supersedes` link for renewals. The claim is revisionable.
- **Verification** (`agency_credential_verification`): a decision
  (verified or rejected), source, verifier, scope, the evidence digest
  ruled on and an effective date. Append-only.
- Actions: `submitCredential` and `renewCredential` (entitled principal,
  own records); `verifyCredential` and `rejectCredential` (local
  permission `verify agency credentials`, a verifier who is not the
  submitter, and an evidence digest that matches the current claim);
  `expireCredential` (maintenance).
- Verification is not readiness and not access. A clearance is recorded
  only as a reference to the authoritative system's answer, never as an
  uploaded document.

### Availability

- **Offer** (`agency_availability`): window, capacity, timezone and
  `fresh_until`. Written by the participant.
- **Hold** (`agency_availability_hold`): written by a coordinator;
  links one offer to one engagement or opportunity, with a reason and an
  expiry.
- Actions: `offerAvailability` and `withdrawAvailability` (entitled
  principal); `placeHold` and `releaseHold` (local permission
  `coordinate agency availability holds`). A hold is placed only on a current,
  not-withdrawn offer.
- A stale offer reads as unknown. Conflicts are shown in a read
  projection and never resolved automatically. A hold is not an
  assignment.

## 2. Roster

Chosen: a stored participation record, not a container. There is no
Roster type; a roster is a read over participation records.

- `agency_roster_participation` has the states active, paused and
  departed (terminal), a person link, an accountable owner and effective
  dates. Every transition appends a revision.
- Actions: `joinRoster` (requires an approved relationship or a current
  personnel arrangement), `pauseParticipation`, `resumeParticipation`
  and `departRoster`.
- Pause changes no access. Departure hands off to personnel offboarding;
  open obligations stay open.

## 3. Questions from earlier Slice 5 pull requests

### Expense permission and later states

- `recordExpense` no longer borrows the engagement coordination
  permission. `recordExpense` and the new `submitExpense` use
  `record agency expenses`: an entitled principal acting on their own
  records, with an active assignment.
- `approveExpense`, `rejectExpense` and `requestReimbursement` use
  `review agency expenses`. The reviewer is not the submitter and reviews
  the engagement the expense belongs to. Reimbursement can be requested
  only for an approved expense.
- Approved is not reimbursed. Only the payment engine's normalized
  outcome marks an expense reimbursed; no Agency action does.
- Implemented in `agency_expense`: the earlier `coordinate agency
  expenses` grant is replaced by `record agency expenses` on upgrade. The
  review grant is not added automatically.

### Agreement

Agreement states keep no transitions in this change. Agreement writes
remain a separate decision.

## 4. Adjacent decisions recorded in the same change

### Proposal (`agency_proposal`)

- **Solicitation**: revisionable; an amendment is a new revision that
  carries the source document digest and deadlines. `decideBid` records a
  pursue or decline decision with a reason.
- **Compliance requirement**: a child of one solicitation revision.
- **Response**: a revisionable draft, linked to the requirements it
  addresses with a coverage status per requirement.
- **Submission**: immutable; records the response revision digest,
  channel, time and receipt reference.
- `submitResponse` requires an approver who is not the author, coverage
  of every mandatory requirement, and either a submission before the
  deadline or a recorded late reason.
- Outgoing requests to vendors and partners are deferred. No type is
  defined for them yet.

### Personnel (`agency_personnel`)

- **Arrangement**: effective-dated facts (kind employee or consultant,
  dates, accountable owner, agreement link and a source for each fact).
  An amendment is a new revision.
- Actions: `proposeArrangement`, `amendArrangement`, `reviewArrangement`
  and `endArrangement`. Review records a classification conclusion by a
  named reviewer and is never automatic.

### Corrections (core `agency`)

- One generic `agency_correction_request` type names its target by type,
  id and revision. The subject of the record submits it
  (`submitCorrection`).
- The target's owning module applies or declines it through its own
  amend action, which cites the correction id. The outcome is recorded on
  the correction. Time amendments keep their existing type.

### Assignment

- There is no separate assignment offer type.
- `acceptAssignment` gains the criterion
  `participant_ready_for_assignment`. Readiness is computed by a
  workforce readiness query at acceptance and is never stored. The
  implemented command does not evaluate it yet.
- `declineAssignment` (offered to declined) is added for the participant
  the offer names.

## 5. Decisions of 2026-12-17

Recorded after the Slice 5 capabilities were implemented. Each is now
implemented behavior.

1. **Roster and a later suspension.** Joining still needs a
   `moved_forward` relationship with an active entitlement. A later
   suspension or revocation does not remove the participation. The roster
   read flags the row `access_suspended`, computed on each read.
2. **No uninstall while records exist.** The base `agency` uninstall
   validator refuses to uninstall roster, availability, credential,
   expense, personnel and proposal, and the base correction records,
   while any of their records, receipts or evidence intents exist. An
   empty install still uninstalls.
3. **Ended arrangements.** A pending correction on an ended arrangement
   can be declined so it closes. It is never applied.
4. **Arrangement reviewer.** The proposer and anyone who authored a
   revision since the most recent review cannot review it.
5. **No workforce module.** `acceptAssignment` stays refused when
   `agency_workforce` is not installed: without the readiness query the
   criterion cannot report ready.
6. **Refused or failed payments.** The outcome is recorded on the
   reimbursement obligation with its outcome id. It is idempotent and
   collision-safe, and the expense stays `reimbursement_requested`.
7. **Holds reserve capacity.** Capacity is measured in hours. A hold
   carries a quantity in hours; a hold beyond the remaining capacity is
   refused with `capacity_exceeded`. The read conflict is
   `holds_exceed_capacity`.
8. **Proposal submission times.** The submission time stays the time the
   receipt is recorded. An optional `delivered_at` from the receipt is
   stored beside it and cannot be later.

## What this change does not do

- Register storage, services, routes or permissions for any type above.
- Change `agency_workforce`, `agency_commercial`, `agency_intake` or
  `agency_engagement` code.
- Wire a host adapter or treat provider content as permission or
  operating instructions.

Fail-closed proofs for unimplemented later states are in
[S5_TEST_PORT.md](S5_TEST_PORT.md). Transfer tables and the unchanged
alpha7 pin are in [S5_TRANSFER.md](S5_TRANSFER.md).
