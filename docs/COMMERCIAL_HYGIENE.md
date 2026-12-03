# Bounded commercial hygiene review

`HygieneReview` owns the resumable count review and `OpportunityQueueFilter`
owns the shared opportunity queue predicates. Both require explicit composition;
neither activates a default commercial hatch or changes record authority.

Map installed opportunity and billing-profile entity types, with optional bundle
restrictions and trusted equality `conditions` (for example, a tenant UUID).
Conditions apply to the upper bound, each batch and each queue count. Field names
and scalar values come from installation composition, never request input.
Opportunity storage must expose `stage`, `next_action_at` and
`changed` using the existing commercial field contract. Supply a private atomic
key/value store, current clock and configuration, a non-expiring exclusive worker
lock, current profile-ownership/billing validation, current viewer authorization,
and a logger. One state partition and lock namespace belong to one installation;
a request parameter must not select another tenant's scope. A change of owner,
entity mapping or tenant requires a distinct store and lock partition: source
checkpoints must never be reused for native records. The host retains current
record-authority and query-field guards throughout worker and status operations;
this class does not grant worker or viewer authority.

The worker takes at most two batches, each bounded to 1–500 records. It fixes an
upper ID bound at the start so incoming records cannot prolong the run forever.
Queue counts share one start time and stalled threshold. Changing that threshold
restarts the review. Current profile reads reset the entity cache; the host must
also validate current ownership and billing policy. No billing field values or
record identifiers appear in the status projection or failure log.

A failed batch preserves the last committed cursor and last successful result.
Retries start after 60 seconds and back off to a maximum of one hour. Completion
replaces the published count result atomically; partial counts remain private.
Status requires current record-view permission, and billing counts require an
additional current permission. Disabled configuration performs no review work.
The worker sends no messages and makes no commercial decisions.

Call `OpportunityQueueFilter::query()` with the installed entity storage. It
creates an AND-root query for all, due, parked-due, stalled or active opportunities.
Callers must then set access checking, scope, ordering and page limits on that
query. Arbitrary existing queries are deliberately not accepted: Drupal exposes
no portable root-conjunction getter, and adding conditions to an OR root could
widen the caller scope. Nested OR scope groups can be added under the returned
AND root. Creating a query grants no access.

Installed kernel coverage exercises bounded recovery, privacy, disabled runs,
threshold changes, backoff, stale profile caches and queue scope on both database
engines. Independent session-lock contention is additionally exercised with a
PostgreSQL adapter. Hosts remain responsible for qualifying their installed lock,
configuration and role adapters.
