# Instruction dispatch storage adapter

`agency_commercial/InstructionDispatch` extracts the durable claim and outcome
transaction from the existing commercial release workflow. It runs against an
installed source/dispatch table pair supplied by the adapter; it does not install
parallel billing authority or send payments. Authentication, current explicit
release permission, issuer enrollment, HTTP/OAuth, CSRF and the payment engine
remain adapter responsibilities. Reauthorize before every release or retry.

The source table provides `id`, `version`, `profile_id`, `digest`, and
`instruction`. The immutable version-1 instruction bytes must match their SHA-256
digest and the requested profile. `profile_id` is the source scope identifier,
not a new Profile entity or a person/organization ownership inference.

The dispatch table provides `instruction_id` (primary key), `state`, `attempts`,
`changed`, `command_key`, `outcome`, `obligation_id`, and `obligation_version`.
Use the existing schema and retry namespace when adapting an installed host.
This preserves instruction identity and previously issued external command keys.
The caller must not let request input select tables or the command namespace.

A required evidence closure receives the claim and outcome and writes using the
same connection. It must throw if evidence cannot persist. The store commits
that write with the state transition. An outer transaction is rejected because
releasing a savepoint cannot make the claim durable before an external request.
The adapter remains responsible for immutable source enforcement and lifecycle
retention; no source creation, deletion, migration or default release service is
introduced by this class.

A sending attempt is protected for 300 seconds. Stale retry reuses the original
external key and increments the attempt counter. Outcomes match the exact
attempt, scope, version, key and digest under a row lock, so a delayed sender
cannot overwrite its replacement. Accepted and refused outcomes are terminal.
An audit failure after transport leaves the sending row intact for reconciliation
or stale retry. Transport and outcome mapping must preserve prior uncertainty.

The Kernel proof uses actual database writes and an independent connection to
observe committed claims. It injects failed evidence inserts, rejects concurrent
claims, exercises late outcomes and retries, and refuses foreign or changed
source facts. It runs on the Drupal 10.6 floor and the 11.x commercial matrices;
the PostgreSQL lane exercises the supported host database as well as MySQL.

Deferred PostgreSQL evidence constraints are also exercised at COMMIT. Cleanup
preserves the original refusal, delivers failed transaction callbacks and leaves
the connection reusable. MySQL has no deferred-constraint equivalent; that one
engine-specific case is skipped there while every other dispatch proof runs.
Response versions are bounded to the signed INT storage range before persistence.
