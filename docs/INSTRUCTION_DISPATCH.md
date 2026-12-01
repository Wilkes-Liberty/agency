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

## Replaceable payment adapters

The commercial dispatch contract does not require Moneta. Each adapter returns
exactly `state`, `reason`, `obligation_id` and `obligation_version`, validated by
`InstructionOutcome` before persistence. States are `accepted`, `refused`,
`failed` and `uncertain`. An acceptance names the engine's obligation and its
positive, signed-INT revision. It does not mean payment or settlement occurred.
Other states carry a bounded reason and no obligation reference. Arbitrary remote
messages, credentials and extra fields are refused. Existing reason codes remain
supported; adapters translate their own failure vocabulary into this contract.

The adapter must bind a remote acceptance to the exact sent instruction and
version before returning it. It owns endpoint discovery, credentials, wire format,
response size limits and provider semantics. It must preserve the command key on
retry and must not turn ambiguous delivery into a definitive pre-send failure.
The durable store independently binds outcomes to the current claimed attempt.

`Payment/MonetaResponse` is the explicit Moneta wire translator. It validates
Moneta's instruction reference and version, bounds its obligation reference and
maps its HTTP/error response into the shared outcome. It performs no network
request and implements no payment execution or settlement. The older
`InstructionReleasePolicy::response()` and HTTP-facts release API delegate to it
for compatibility. New release-policy callers supply an `outcome` array; no
Moneta response fields or HTTP status are required by that path.

An alternative synthetic adapter with a differently shaped response is exercised
through real instruction claim, outcome persistence and terminal replay refusal.
This verifies the contract; it does not qualify another payment provider.

Agency owns merchant invoice creation and lifecycle, including commercial
corrections. Engines own accepted payment obligations, execution, receipts,
refunds and settlement facts. A statement, invoice, payment instruction and
receipt are separate records. Existing hosts retain invoice authority until a
separately verified transfer; this adapter change moves no invoice records.
