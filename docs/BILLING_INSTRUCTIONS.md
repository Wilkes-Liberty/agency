# Billing instructions

`agency_commercial\BillingInstructions` prepares an exact positive amount,
records an immutable one-off instruction and a held dispatch row with zero attempts, and rechecks
current source authority before an engine can consume that instruction. It does
not send payments, settle obligations or create invoices. Agency owns invoice
creation and lifecycle; execution belongs to an independently selected engine.

Construct it with mapped instruction/dispatch tables, an advisory-lock namespace,
and callbacks for current operator authorization, configuration, source evidence,
actor identity, UUID generation, a server-side confirmation signing key and
required transactional audit. The signing key must be stable, secret and at
least 32 bytes; never send it to a caller or store it in the draft. The source
adapter must lock and read current review, agreement and account facts on the
same connection; protected files and identity policy remain adapter concerns.
Authority reads pass `FALSE` for operator authorization, because authenticated
engine enrollment is a separate caller boundary. Optional profile UUIDs further
restrict that enrollment. Never expose the private stored snapshot.

Configuration remains closed outside local, staging and test environments.
Preparation uses configured currency scales and decimal text, never floats.
The confirmation token is a purpose-bound HMAC over the complete draft,
including its original expiry. Recomputing a public checksum cannot renew it.
Issuance validates identities and money bounds independently, verifies the
authenticator, then rechecks current evidence and configuration. Rotating the
signing key invalidates outstanding confirmations; prepare them again. An exact command retry returns its
original receipt even if source authority has since been revoked; it cannot
create another instruction, and current authority still denies engine use.

Instruction, held dispatch and required evidence share one transaction. Return
success only after that scope commits; caller-owned outer transactions retain
control over final commit. Adapters must not perform external side effects here.

## Qualification failure cases

Real PostgreSQL storage checks must cover invalid and retokened monetary input,
changed command facts, revoked operator/source authority, stale confirmation,
restricted enrollment, private snapshot leakage, absent required audit, deferred
COMMIT failure, caller rollback and a competing actor/command writer. A source
outage must never become an allow response. Failed preparation and authority
transactions must release their scope without reporting successful persistence.
