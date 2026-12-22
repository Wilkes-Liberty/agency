# Bounded private record search

`agency_commercial\Search\PrivateRecordSearch` owns the bounded search window,
filter vocabulary, current-metadata comparison and pagination after access checks.
It returns only fixed non-financial metadata, identity and a next-page flag.
It never returns backend totals, facets or indexed content as authoritative data.

The explicit installed adapter supplies supported record-type filter values,
current authorization, a bounded backend query and a current source projection.
The backend receives keys, validated filters, offset and limit (100). It returns
candidates with a unique string `key`, opaque `subject` and scalar `indexed`
metadata. It must throw on failure and preserve a stable ordering across batches.
The current projection adapter invalidates both entity caches, reloads persisted
source facts, checks entity and every searchable source-field permission, and
returns `entity_type`, string `id` and `Metadata::TYPES`, or NULL when hidden.
Search providers, credentials, collection names and source mappings remain host
adapters. No service is enabled and no installed storage authority changes.

Adapters must restrict matching to the fields in `Metadata::TYPES`. Extra
indexed fields or a record type outside the installed mapping exclude a hit,
even without a type filter. Every indexed property must equal its current
counterpart. Hidden and obsolete
matches consume candidate work but no visible page slots. Duplicate keys are
ignored. Pages contain at most 25 hits; at most 20 pages and 2,000 candidates are
considered. An oversized batch is refused. Authorization is rechecked during
processing and before returning, so withdrawal refuses the whole response.
The limit is a bounded view, not a promise that every remote match was scanned.

Qualification uses persisted synthetic records, including independent SQL edits,
hidden and repeated candidates, pagination, scan limits, provider failures and
authorization withdrawal. The host integration also verifies a real local search
engine and rejects stale indexed matches after persisted changes. This does not
qualify any particular hosted engine or multi-tenant installation.
