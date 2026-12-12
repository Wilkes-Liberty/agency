Registers internal intake-submission storage. Enabling it copies no host
data and transfers no intake authority. Entity access is denied by
default. Access-checked entity queries return no rows while stored
records exist. There are no routes, forms, Views or menu links.

Inquiry validates generic intent and platform choices. Constants are
the source of truth; an optional catalog may add product names and
never replaces the generic choices. Overlay catalogs, FormProvenance
and vendor option ids stay host. BusinessSubmissionMapper copies
inquiry and account fields from submitted values, drops private
tokens and résumé values, and refuses unbound staff or hiring form
ids. TicketSubmissionMapper copies allowlisted ticket fields and
caps priority at Medium. JSM option ids and customfield keys stay
host. IntakePolicy validates an injected catalog; explicit
declarations fail closed. Overlay catalogs and Webform third-party
settings stay host. Inquiry, BusinessSubmissionMapper, TicketSubmissionMapper and
IntakePolicy are not runtime services. They do not enqueue, create
tickets or grant access.

Vendor transport stays a host adapter. Default dispatch, outbox,
policy, queued-delivery and governed-tools ports stay unavailable
so legacy remains the only writer. UnavailableIntakePolicy remains
the deny-closed hatch and still shares not_found without a payload.
`IntakeComposition` qualifies host table, lock-prefix and key-value
mappings before constructing `OutboxReceipts`, `OutboxActions`,
`RequestDelivery` and `MappedIntakeTools`. Incomplete mappings refuse.
`MappedIntakeOutbox` is an explicit hatch adapter over those writers;
hosts replace container services only after composition qualifies. See
[intake composition](../../docs/INTAKE_COMPOSITION.md).
Missing tenant claims use missing_tenant_claim. Missing and foreign
intents share not_found without a payload. Pending occupancy reuses
UncertainDelivery.
Caller-facing replay of a consumed key is not_found. Generic form
mechanics, mail copy, authored locale and notification language
stay with the host. Payload JSON is stored as a long string.
`SqlDispatchKeyStore` is an explicitly mapped SQL occupancy adapter for
dispatch keys and intent digests. The default `agency_intake.dispatch_keys`
hatch stays unavailable; Memory remains test-only. See
[dispatch key store](../../docs/DISPATCH_KEY_STORE.md).

QuarantineReceipts owns mapped receipt classification and atomic release into
local action intent and required evidence. It installs no schema or service;
host policy, proxy verification, permissions and delivery stay explicit adapters.
See [the receipt contract](../../docs/QUARANTINE_RECEIPTS.md).

OutboxReceipts is an explicitly mapped SQL persistence adapter. It preserves
the original submission/action and actor metadata, joins receipt transactions,
claims only due work outside an enclosing transaction, and compares the observed
state plus attempt when recording an outcome. A late worker cannot overwrite a
newer claim or terminal result. It performs no transport or authorization.
See [receipt storage](../../docs/OUTBOX_RECEIPTS.md).

OutboxActions is the portable coordinator over that store. It acquires the
host lock prefix, lets prepare skip or finish without an effect, claims due
work, runs a host effect, and fences succeeded, queued retry, dead and
pending_reconcile outcomes. Drain isolates one action's persistence failure
from others. Source eligibility, quarantine, current policy, vendor transport
and credentials stay host adapters. There is no default service.

AttributionReceipts is an explicitly mapped SQL persistence adapter for
write-once first-touch and page-context snapshots. The unique source UUID
preserves the first insert; repeated captures never rewrite touch or content.
`dimensions()` sanitizes host content-field maps and skips reserved keys.
Provenance normalization, path resolution and node access stay host.
See [attribution storage](../../docs/ATTRIBUTION_RECEIPTS.md).

RequestDelivery owns the durable pending/final receipt and advisory-lock
sequence for a mapped service request. The host supplies its existing
key-value collection and lock prefix, fresh source/policy preparation, vendor
creation and evidence callbacks. An uncertain transport outcome or a local
failure after remote creation retains the receipt for reconciliation; a
definitive rejection releases it for retry. `recover()` clears only a pending
marker after host reconciliation confirms no remote create; final receipts
stay. Existing pending or final receipts never call create again, even after
the advisory lease expires. Run this worker outside an enclosing database
transaction so its claim survives remote work. It does not replace the
outbox's dispatch identity or create a second intent. See
[request delivery](../../docs/REQUEST_DELIVERY.md). There is no default
service, vendor credential or authorization grant.

DeliveryStatus reads that same mapped marker collection without loading
submissions. It classifies absent, pending and delivered states, withholds
non-key stored values, looks up exact external keys and lists a bounded
pending set. Governed tools must not dump these operator fields by default.
See [delivery status](../../docs/DELIVERY_STATUS.md).

## Capability planning

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the complete domain
scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change this module's current storage or service ownership.
