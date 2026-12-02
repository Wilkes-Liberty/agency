# Agency Billing

**Development scaffold, not an implemented capability.** This optional module
is hidden from Extend. Its only dependency is the Agency foundation. Installing
it creates no domain data, authority, route, permission or provider connection.
No invoices, payment operations or engine dependency are installed.

## Intended outcome

Merchant invoice creation, review, issuance, corrections and obligation tracking.

## Ownership and compatibility

Invoice lifecycle belongs to Agency. Use replaceable payment-engine adapters; Moneta is one implementation. Provider acceptance is not settlement. Retain `agency_engagement` invoice draft rules and `agency_commercial` billing instructions and payment outcome adapters until a compatible versioned transfer is implemented. Tax calculation, payment execution and payroll require explicit specialist contracts.

The directory reserves this machine name within the Agency package only. It
is not a separate Drupal.org project or a registry-level namespace reservation.

## Integration requirements before implementation

- **File Gate:** protected attachments must use its authorized delivery contract;
  record references, not copied file bytes or public URLs. A scan, upload or
  signed link is not permission to disclose a document.
- **Field Guard:** entity access and explicit field grants apply to reads, writes,
  queries, serialization, exports and tools. Audience projections must not leak
  restricted fields through errors, caches or relationship expansion.
- **Audit Chain:** consequential actions require minimized evidence through the
  existing durable outbox and public logger contract. Persist business state and
  required intent together; retries use stable event identities. Evidence excludes
  document bodies, private field values, credentials and payment instruments.

These are implementation acceptance criteria, not installed integrations. Declare
runtime dependencies only in the module that actually calls their contracts;
missing required providers must refuse the affected operation.

## First complete slice

Specify one actor journey with its record owner, states, grants, tenant boundary,
input/output contract, provider dependencies and recovery path. Demonstrate success,
unauthorized and cross-tenant denial, stale input, duplicate/replayed requests,
provider outage and required-evidence failure where relevant. Reuse existing
integration proofs for unchanged behavior. Do not add a generic CRUD bypass.

See the [capability plan](../../docs/CAPABILITY_PLAN.md)
and its shared integration and release conditions.
