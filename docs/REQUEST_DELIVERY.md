# Mapped service-request delivery

`agency_intake/RequestDelivery` owns the durable pending/final receipt and
advisory-lock sequence for one mapped service request. It installs no schema or
service. The host supplies its existing key-value collection and lock prefix,
fresh source/policy preparation, vendor creation and required evidence.

## Outcomes without duplicate creates

| Path | Marker | Next create |
| --- | --- | --- |
| Submitted | Final opaque external id | Never |
| Failed (definitive) | Deleted | Allowed once eligibility returns |
| Uncertain transport or late local failure | `pending` retained | Never until recovery |
| Recovered | Pending cleared only when still `pending` | Allowed; final ids refuse recovery |
| Observed existing receipt | Unchanged | Never |

`recover()` takes the same lock namespace as `process()`. Contended leases and
final receipts return false without mutation. Run the worker outside an enclosing
database transaction so the pending claim survives remote work.

## Proofs

Kernel cases cover concurrent runners, repeated queue items, uncertain retention,
definitive-failure release, late evidence uncertainty and recovered pending
retry with a single successful create. Vendor transport, tenant mappings and
authorization stay host adapters.
