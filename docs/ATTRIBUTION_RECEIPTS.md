# Attribution receipt storage

`agency_intake/AttributionReceipts` owns write-once SQL snapshots of private
first-touch metadata and resolved page context for an explicitly supplied
existing table. It installs no schema or service; the default hatch remains
unavailable. It does not confer tenant or business authority.

Call `record()` inside the source receipt transaction with server-owned touch
and content bags. The unique `source_uuid` preserves the first insert; a
repeated capture never changes touch or content. A rollback of that source
transaction also rolls back the snapshot. `snapshot()` reloads stored bags or
returns empty arrays when absent. Old receipts keep unknown context; callers
must not reconstruct today's node into a missing row.

`dimensions()` sanitizes a host Settings map of content-field dimensions.
Each entry names a context key, a node field, a type (`value`, `terms` or
`term`) and an optional bundle list. Reserved keys (`source`, `label`, `nid`,
`bundle`, `path`, `langcode`, `vid`) and malformed entries are skipped.
Provenance normalization, Webform loading, path-alias resolution and node
access stay host adapters.

The table preserves these existing columns:

| Column | Contract |
| --- | --- |
| source_uuid | varchar(128), primary key; opaque receipt identity |
| touch | big text JSON object; first-touch metadata fixed at insert |
| content | big text JSON object; page context fixed at insert; may be `{}` |

Six real SQL and sanitization cases cover original-input preservation,
independent receipts, receipt rollback, missing and mismatched identity,
invalid mapping, malformed dimensions and visible persistence failures.
They pass on Drupal 10.6 and 11.4 with PostgreSQL. Removing insert-only
merge fencing makes the replay test fail. All six cases are required in
each supported CI lane, including MySQL.

Host Webform presentation, FormProvenance, locale/mail copy and JSM
gateways remain adapters; this package still installs no attribution hatch.
