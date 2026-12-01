# Pipeline and activity write adapters

`PipelineTransitions` locks the installed opportunity row and checks the current
revision before permission evaluation and mutation. Source-language stage labels
are supplied by the host; active stages precede `won`, whose write belongs to the
separate conversion contract. Lost and parked records consult their latest active
stored revision before advancing, so holding states cannot bypass service stages.
Forward moves advance exactly one exit; reasoned backward corrections are
allowed. Same-stage writes refuse. Lost/parked reopening retains the history bound. The stage write
and required activity append share one transaction. A failed outer commit clears
both opportunity and activity caches, including rows observed by nested write
hooks before rollback.

`ActivityAppend` serializes a first arrival using an actor-scoped request key and
an explicit PostgreSQL advisory-lock namespace. Replays compare a canonical fingerprint of every original input field, including
field presence and exact string values, and recheck current access. Operator
corrections to the activity do not rewrite its original request receipt. Caller fields
cannot supply server metadata or change the request's parent. The host guarded
writer enforces entity fields, parent authority and required evidence.

The host supplies current authorization and guarded persistence callbacks,
installed record type IDs, stage labels and the existing lock namespace.
Activity storage additionally supplies a receipt table with `request_key`
(varchar 64 primary key), `input_hash` (varchar 64) and `activity_id` (integer),
all non-null. Install that table before adopting the caller. Historical
activities without original receipts remain readable but their request retries
refuse without mutation; do not invent fingerprints from edited records. These
classes do not register services, add routes or activate authority. A paired
host must preserve all of those inputs and keep evidence writes on the same
connection. Both adapters finish their owned transaction scope before returning
and recover failed PostgreSQL commits before a retry. An enclosing transaction
continues to own its overall commit.

Fourteen real-storage cases cover stale revision rejection, backward correction, history-aware reopening,
conversion refusal, revoked access, evidence rollback and retry, exact activity
replay, spoofed fields, an independent writer and deferred COMMIT failure. The
same cases run on Drupal 10.6 and current Drupal with PostgreSQL 16.
