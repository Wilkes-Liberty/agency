# Delivery status reads

`agency_intake/DeliveryStatus` reads an explicitly supplied key-value collection
of delivery markers. It installs no schema or service and never loads a
submission entity, so submitted payloads cannot reach a caller through it.

Construct it with the same collection `RequestDelivery` writes. The default
pending marker matches `RequestDelivery::PENDING_MARKER`. Host adapters may
pass a different marker only when an existing store already uses one.

`lookup()` classifies one positive submission id as absent, pending or
delivered. Plain service-desk keys matching `EXTERNAL_KEY` are returned;
other stored values (URLs, tokens, arrays) report delivered with
`withheld: true` so the raw value is never repeated. `lookupByExternalKey()`
requires a plain key, compares exactly, skips non-submission store keys and
never matches substrings or withheld shapes. `listPending()` returns at most
`PENDING_LIST_LIMIT` positive ids in ascending order after scanning at most
`SCAN_CAP` records.

Three real key-value cases cover absent/pending/delivered/withheld
classification, exact external-key hits with junk-row skips, invalid key
refusal and bounded ordered pending lists. They pass on Drupal 10.6 and 11.4
with PostgreSQL. Removing withheld handling makes the URL lookup assert the
raw value. All three cases are required in each supported CI lane, including
MySQL.

Governed `IntakeToolsInterface` hatches stay unavailable by default and must
not dump these richer operator fields. JSM gateways and Webform presentation
remain host adapters.
