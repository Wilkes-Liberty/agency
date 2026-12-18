# Agency Expense

This module registers expense storage and five actions: `recordExpense`,
`submitExpense`, `approveExpense`, `rejectExpense` and
`requestReimbursement`. Enabling it creates no expenses, routes, forms,
Views or menu links. It copies no host data and grants no relationship,
assignment, engagement or roster authority.

Ontology YAML marks Expense, its five actions and the `expense_assignment`
link as implemented. Agency is the sole authority for this type; there is
no Chronicle source.

## Record type

| Ontology row | Machine name | States |
| --- | --- | --- |
| Expense | `agency_expense` | `drafted`, `submitted`, `approved`, `rejected`, `reimbursement_requested`, `reimbursed` |

`status` is a list field whose allowed values are exactly these states, so
Views can filter on it. Only the actions below change it. Every change
saves a new revision; earlier revisions are never rewritten.

| Field | Marking | Notes |
| --- | --- | --- |
| `amount` | financial | Positive decimal, at most four places. |
| `assignment_uuid` | internal | The assignment the expense belongs to. |
| `category` | internal | Term in the `agency_expense_category` vocabulary. |
| `receipt_reference` | confidential | File Gate object UUID. Receipt bytes never live on the expense. |
| `reviewer_uid` | internal | Account that approved or rejected. The submitter is `owner_uid`. |
| `rejection_reason` | confidential | Required on rejection. |

Entity access is denied by default, including for user 1. Access-checked
entity queries return no rows.

## Expense category vocabulary

The module ships the `agency_expense_category` taxonomy vocabulary as
optional config with no terms. Terms are installation configuration.
`recordExpense` accepts an optional `category_uuid` naming a published term
in that vocabulary; any other term is refused.

## Grants

| Permission | Actions |
| --- | --- |
| `record agency expenses` | `recordExpense`, `submitExpense` and `attachAssignment` on the holder's own expenses |
| `review agency expenses` | `approveExpense`, `rejectExpense`, `requestReimbursement` |

The ontology uses the same permission names.

Both are explicit grants on a fresh, active, non-anonymous account. User 1
does not satisfy them through the administrator shortcut. Neither grants
nor requires an `agency_engagement` permission.

## Submission criteria

Criteria are checked inside the action's transaction, before the write.

| Criterion | Actions | Refusal |
| --- | --- | --- |
| `active_assignment_exists` | record, submit | `no_active_assignment` |
| `owner_holds_assignment` | attach | `no_active_assignment` |
| `approver_is_not_submitter` | approve, reject, request | `self_review_denied` |
| `approver_reviews_engagement` | approve, reject, request | `not_engagement_reviewer` |

Assignment and engagement review answers come from the
`agency_expense.assignment_authority` service
(`ExpenseAssignmentAuthorityInterface`). The shipped adapter,
`EngagementAssignmentAuthority`, resolves the acting account's person
through the shared `agency.person_binding` port and asks
`agency_engagement.assignment_authority`
(`Drupal\agency\Assignment\AssignmentAuthorityInterface` in the base
module). Those reads run inside the expense transaction with locking
reads, so a reviewer assignment revoked by a transaction that has already
committed is seen, and one revoked later is ordered after the expense
write. Only accepted assignments on active engagements count. Without
`agency_engagement`, or without a person binding, every answer is no and
the criteria refuse. An installation can still replace the service.

## Actions

All actions take an idempotency key (`^[A-Za-z0-9_.:-]{8,128}$`) and an
optional `not_after` deadline. Lifecycle actions take `expense_uuid` and
the `revision_id` the caller saw; a stale revision or wrong state is
refused with `conflict`.

| Action | From | To | Extra input |
| --- | --- | --- | --- |
| `recordExpense` | none | `drafted` | `amount`, `assignment_uuid`, optional `category_uuid` |
| `attachAssignment` | `drafted` | `drafted` | `assignment_uuid` |
| `submitExpense` | `drafted` | `submitted` | optional `receipt_reference` |
| `approveExpense` | `submitted` | `approved` | none |
| `rejectExpense` | `submitted` | `rejected` | `reason` |
| `requestReimbursement` | `approved` | `reimbursement_requested` | none |

`attachAssignment` is for an expense recorded before an assignment was
required. Only the owner may call it, only while the expense is `drafted`
and has no assignment, and only for an assignment the owner holds. An
attached assignment is never replaced (`conflict`).

Deny paths are checked first: a caller-supplied `tenant`, unknown fields,
a passed deadline, a malformed key, a missing grant, invalid input. The
same account, key and payload returns the original receipt after current
authority and criteria are rechecked. A changed payload on a reused key is
refused.

Required evidence is inserted in the same transaction as the revision.
Evidence metadata is limited to event id, expense id, revision id, actor
hash, state and effective time. Amounts, assignment ids, categories,
receipt references, reasons, contacts, tokens and files are forbidden
there.

## Reimbursement

Approved is not reimbursed and moves no money. `requestReimbursement`
queues one obligation row (obligation id, expense id and revision, amount)
in the same transaction. `ReimbursementObligations::pending()` lists
obligations without an outcome for an installation's payment-engine
adapter. This package sends no payment request.

`ReimbursementObligations::recordOutcome()` accepts exactly
`obligation_id`, `outcome_id` and `state`: `settled`, `refused` or
`failed`. A `settled` outcome is the only path to `reimbursed`. A
`refused` or `failed` outcome is stored on the obligation with its outcome
id and closes it; the expense stays `reimbursement_requested` and gains no
revision. Every outcome writes one evidence intent. The same outcome id
and state return the original receipt with no second revision or event.
Any other outcome for an obligation that already has one is refused with
`collision`.

## Uninstall

The base `agency` uninstall validator refuses to uninstall this module
while it holds any expense, history row, obligation, idempotency receipt or
evidence intent: "Agency recovery or evidence records must be retained".
An empty install uninstalls normally.

## Upgrade

Update `11001` installs the options and taxonomy modules if needed, adds
the new fields and the obligation table (with its outcome state column), converts `status` to the list
field and installs the category vocabulary. The post-update replaces
`coordinate agency expenses` with `record agency expenses` on every role
that held it. The earlier grant authorized recording only, so the review
grant is not added; grant it explicitly. Existing expenses without an
assignment cannot be submitted until they name one.

## Authority

| Domain | Authority | Source today | Import | Switch-over |
| --- | --- | --- | --- | --- |
| Expenses | Agency | none | none | none |

The engagement assignment adapter ships and is the default. The person
binding behind it and the payment-engine adapter are installation
configuration, not a second authority.

## Capability planning

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the complete domain
scope and File Gate, Field Guard and Audit Chain integration acceptance.
