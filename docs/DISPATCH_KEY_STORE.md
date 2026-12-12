# Dispatch key store

`agency_intake/SqlDispatchKeyStore` owns durable occupancy and digest binding
for an explicitly supplied existing table. It installs no schema or service;
`agency_intake.dispatch_keys` remains `UnavailableDispatchKeyStore` until a
host replaces it. `MemoryDispatchKeyStore` stays test-only.

Construct the SQL store with a mapped table that preserves:

| Column | Contract |
| --- | --- |
| dispatch_key | varchar(191), primary key; opaque idempotency key |
| intent_digest | varchar(191), unique; digest bound to one key |
| occupancy | varchar(32); `reserved`, `uncertain` or `sent` |

`reserve()` inserts `reserved` occupancy. Empty key or digest, identities
longer than 191 bytes, a `sent` key, a digest already bound to another key
and a digest mismatch on an existing key are `not_found`. Retry of
`reserved` or `uncertain` occupancy with the same digest succeeds.
`rememberUncertain()` and `rememberSent()` update only a previously reserved
row; a missing key is `not_found`. `occupancy()` returns the stored state or
NULL for unknown or empty keys.

Contended inserts fall through to the same refusal rules after unique-key
conflicts on `dispatch_key` or `intent_digest`. Database failures that are
not identity conflicts throw. Vendor transport, credentials and when to
mark uncertain versus sent stay with `DispatchOrchestrator` and the host
gateway.

Six real SQL cases cover reserve/retry/uncertain/sent transitions, sent and
digest conflicts, remember-without-reserve, competing connections, invalid
table mapping and visible persistence failures. They pass on Drupal 10.6
and 11.4 with PostgreSQL. Removing the unique digest index makes the
competing-connection case fail to refuse. All six cases are required in
each supported CI lane, including MySQL.

Quarantine purge, FormProvenance, locale and mail copy remain host adapters.
