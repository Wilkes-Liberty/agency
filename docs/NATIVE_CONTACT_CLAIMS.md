# Native contact claim custody

Failure cases for live claim custody: unqualified append authority, a missing or
replaced tenant root, changed replay bytes, duplicate event identity, evidence
outage, a callback changing the new row or root, and an enclosing rollback must
never leave a new or altered claim. A source event must retain its exact original
text and root identity. A native reader must include migrated claims without
copying private content into a second store. Bound and unresolved claims need
separate current authorization; result pages remain bounded.

Live operations require explicit installation composition after Agency ownership.
Existing migration guards remain limited to restore/read and cannot authorize a
live append. The live guard must verify the tenant and current authority, serialize
this claim scope through commit, and supply required same-transaction evidence.
No public route, transport, default service authority or raw source payload writer
is introduced. The existing source-claim table remains the single custody store.

An idempotent retry retains the first captured timestamp. The incoming timestamp
is excluded from equality; claim bytes, source token and root identity must match.
Transaction manager, connection and scope IDs are checked after every callback;
reusing a transaction name cannot move a write into a replacement transaction.

`NativeSourceClaims` composes a locked eligible-source callback, the native exact
matcher and the guarded store. It retains conflicting submitted labels as claims
without changing reviewed contacts, creating identities or granting consent.
The source, selected match and current private comparison values are rechecked
after required evidence. Changed source bytes refuse and roll back. Existing
source tokens are preserved; exact retries add neither rows nor evidence.
