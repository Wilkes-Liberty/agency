# Commercial billing reviews

`BillingReviews` owns the mapped append-only approval/revocation record and its
current-evidence decision. It neither creates invoices nor executes payments.
Install the explicit review table with the documented fields already used by the
host, and supply current authorization, signed-evidence snapshot, profile access,
reviewer eligibility, actor identity and required-evidence adapters. No default
service, schema owner or financial authority is registered.

Review writes use PostgreSQL subject-wide transaction advisory locks, so two
opportunities for one profile cannot bypass each other. Optimistic review IDs
reject intervening decisions. An exact retry must preserve actor, opportunity,
decision and evidence; it creates no second row. Revocation retains current
profile access requirements but can proceed when signed evidence or policy is
unavailable. Required evidence shares the transaction; statement errors, deferred
COMMIT failures and outer rollback cannot leave a successful partial approval.

A stored approval is not continuing authority. `isCurrent` compares a well-formed
nonempty evidence digest, the current reviewer's eligibility, and explicit tax/PO
applicability against a fresh snapshot. Missing conditional facts deny a `provided`
choice; `not_applicable` remains an explicit operator decision. Callers obtain the
latest record and current source facts under their documented consistent locks.
The `latest` reader itself is an internal storage port, not an access grant.

Host adapters retain field permissions, exact client/profile identity, private
signed-document access, current policy configuration and evidence construction.
Current entity reads and reviewer reads must invalidate stale cache before those
checks. The Agency invoice lifecycle and the selected payment engine's execution
and settlement remain distinct responsibilities.

`CommercialBillingReviewsTest` uses real SQL review/evidence tables and independent
connections, covering retries, stale/current evidence, permission denial, reviewer
revocation, conditional facts, outage revocation, audit failure, failed COMMIT,
caller rollback and subject-wide writer exclusion. PostgreSQL-specific cases are
explicitly required in CI and are not represented as MySQL qualification.

## Current review reads

`reviewId`, `inspect` and `status` use the same subject-wide lock as review
writes, then check current read authorization. The supplied profile access and
snapshot adapters retain installed field permissions. Status rechecks the latest
approved decision, current evidence and current reviewer; policy/evidence
refusals return false, while access denial and infrastructure failures propagate.

Every read explicitly finishes its owned transaction scope before returning its
result. A deferred commit failure cannot become a successful token, snapshot or
status. Nested calls join the caller transaction and keep its outer lifetime.
Qualification covers current denial and changed reviewer/evidence, real deferred
PostgreSQL failure and independent lock contention during authorization.

`instructionEvidence` runs inside the caller's transaction and binds the exact
latest approved review to its original opportunity. Its source adapter returns
`facts` plus separately authorized `tax_present` and `po_present`; the returned
instruction facts retain their existing shape, with the original review attached.
Operator paths additionally invoke the permission-filtered snapshot. Machine
paths recheck the stored reviewer's current authority without impersonation.

`collection` owns its read transaction, resolves one subject through the supplied
lookup, and verifies current profile UUID, canonical account number, evidence,
reviewer and conditional facts. It returns only allow, deny or unavailable.
Infrastructure or deferred commit failure returns unavailable, never allow.
Status checks subject access before exposing every result, including absent or
revoked approval and policy refusal, while preserving evidence lock order.

Revocation accepts opportunity ID zero when the operator has not loaded evidence.
Current reviewer authorization, profile access, optimistic review identity and
required audit remain mandatory. Approval requires a positive opportunity and
current evidence. Revocation can therefore proceed during evidence outages and
its exact retry preserves the original zero-opportunity receipt.
