# Bounded commercial tool requests

`ToolSession` owns the per-credential request boundary: exclusive execution,
finite persistent request and record budgets, strict operation inputs, fixed
record projections, response-size bounds and required completion/denial evidence.
It requires explicit composition and activates no default service.

Supply the connection shared by domain writers and completion evidence, a
persistent Drupal flood backend, trusted tenant-isolated event/actor namespaces,
current bounded configuration, current credential policy, a non-expiring
credential lock, mapped operation dispatch, cache recovery and current record
access policy. Credential scope is selected by the installation, never by an
input payload. The identity adapter must re-read current authority; the record
adapter must load current authorized records. The request lock covers completion
or rollback before it is released. Remote work must not run inside this scope.

Tool requests own an independent root transaction. They refuse an enclosing
transaction because releasing the credential lock before an outer commit would
allow budget refunds or concurrent requests against uncommitted results. The
request counter is persisted before the owned transaction, so a failed mutation
still consumes a request. Record counters and domain effects join the transaction.
Required completion evidence failure, response overflow, credential drift and
failed root commits roll back domain writes and reset mapped entity caches.
Required denial evidence is written after rollback, including credential drift
and exhausted request budgets after obtaining the lock. Evidence failures
propagate.

Current identity is checked after obtaining the lock, before every record
projection and before recording completion. Projections outside an active
request are refused. The fixed contact/opportunity projection omits private
contact details and billing facts. Mapped activity and billing-checklist adapters
retain their own current access and safe result contracts. Agency validates
operation scope, scalar input shape and every nested create/update field
against the same vocabulary as flat tool discovery before dispatch; domain writers still
own field semantics, revisions and retry identity.

Configured ceilings are 60 requests, 50 disclosed records per minute and 65,536
response bytes; configuration can only tighten them. List inputs are bounded to
50 records and a nonnegative integer cursor. No tool can reassign ownership or
inject unknown protected update fields. Payment execution is outside this API.

Installed tests use real SQL, persistent flood counters, a private record field,
required evidence failures and independent credential state. PostgreSQL additionally
exercises a competing connection and a deferred root-commit failure. Host tests
qualify the mapped operation services and their current role/file adapters.
