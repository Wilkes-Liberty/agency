# Agency Commercial Contacts

This optional capability owns private revisioned person-shaped
`agency_commercial_contact` records. Organization-shaped contacts use the
separately owned workforce Organization root. Neither root is a Discovery
Person or an entitlement.

The contact carries the source-compatible typed email, telephone, address,
restriction, attribution and other commercial values. Original owner and
optional client User IDs remain distinct from their verified UUID bindings.
A Person UUID may remain absent. Merge targets carry their original contact ID,
reviewed root kind and UUID, allowing either root kind without pretending every
target is a person-shaped entity reference.

Generic access and access-checked queries are denied. There are no routes or
forms. The default write guard refuses; an explicit qualified command must own
the exact object, tenant, current actor, immutable fields and transactional
evidence. Every ordinary save also uses the shared `crm_contacts` ID and VID
allocator. Its enrollment must cover source and both target populations. No
independent target sequence is a qualified fallback.

The private `agency_organization_commerce` component uses the Organization UUID
and original revision ID. It has no separate entity identity or independent
revision sequence. Current selection comes from the Organization root, never
from a second component pointer. Typed columns retain source contact and address values,
including absent item lists, NULL properties, empty strings, exact integers,
booleans, original user IDs and their verified UUIDs. The decoded value tree is
compatible with `ContactProjection::inverse()`.

`OrganizationCommerceHistory` checks current root authority and stricter private
commercial access separately, both before and after reading. Its default guard
refuses. Append requires the qualified command's existing root-write transaction
and required evidence on that same connection. The command must propagate errors
and roll back its outer root write. Exact retries do not append evidence twice;
changed retries refuse. Callback drift and loss of the owned transaction refuse.
Component-only retained history blocks module removal even without root rows.
Guards must use current authority, never an older cached or transaction-snapshot
decision, and must not commit or perform external transport.

`ContactHistory` orchestrates one complete preflighted population: every person
and Organization root, private commerce history and scoped source claims. The
target must be empty or an exact prior copy across those stores together;
roots without claims or orphan claims refuse before any write. Exact retries
add no population evidence. Inverse reconstruction reads roots and claims from
current locked SQL, and `manifests()` builds retained structural lineage maps
for MigrationRunner and LineageStore. Whole-population host qualification and
production commands remain separate work.
Do not populate these roots by ordinary creation to simulate identity-preserving
copy: caller-selected IDs, ordinary restoration and history deletion refuse.

## Reviewed history restoration

`agency_commercial_contacts.root_restorer` restores a preflighted root's exact
ID, UUID, revision IDs, typed values and selected default through the installed
Drupal table mapping. It does not use ordinary entity saves, allocate replacement
identities or change historical timestamps. Conflicting occupied identities,
target-only revisions and changed retries refuse. Required evidence and root
writes share the caller's transaction; callback changes are checked before
returning and cached roots are invalidated.

The restoration guard defaults to refusal. A qualified copier must supply current
source authorization, a complete reviewed projection, tenant binding and a writer
fence covering both target populations and every source writer through commit.
The enclosing copier must also retain Organization commerce rows, source claims,
lineage and whole-population inverse reconciliation. This root helper does not
establish those capabilities or change business authority. Ordinary restore and
generic entity access remain denied; all later writers need shared allocation.

## Native history reconstruction

`ContactRootProjection` reconstructs each restored root from current locked SQL
rows and the private Organization commerce component. Only structural source
layout, language and reviewed identity bindings come from the trusted migration
map; business field values come from the target. This lets the copier detect
stored drift instead of echoing cached source values as apparent reconciliation.
It requires a qualified private reconstruction guard and enclosing transaction;
the default service refuses. The read guard verifies the retained structural map
and current authority; the separate restoration guard still requires the exact
complete preflight values before a write. Both root and commerce access apply.

Missing or extra revisions, tenant/identity changes, disclosed private Organization
names and changes during authorization callbacks refuse. Shared fields in the
current base row must agree with the selected revision before reconstruction;
overlaying revision fields cannot conceal a different current value.
A changed stored business
value appears in the returned projection so the caller's exact comparison fails.
Population orchestration, claim custody and inverse proof live in
`ContactHistory`. Durable host map custody and writer fencing remain host work;
this internal reader is not a public contact API.

## Retained reconstruction mapping

`ContactLineageManifest` produces the existing version-1 migration history
manifest plus a versioned contact projection map and source/native tenant scope.
Revision digests cover the complete original source-shaped history. The retained
map keeps layout, revision IDs/language/default flags and reviewed root bindings;
it removes business field values and per-revision reference payloads. This is
private metadata, not a public or anonymous representation.

After JSON persistence, `reconstruct()` reads actual native values through
`ContactRootProjection` and checks the entire resulting manifest. Changed values,
scope, history or default selection fail reconciliation. Supplying a map cannot
authorize its own read. A qualified copier must obtain it from immutable lineage
under its current private guard and writer fence, then separately reconcile the
complete population, referenced accounts and source claims.

The host copier supplies these manifests through `HistoryCopierInterface`;
`MigrationRunner` and `LineageStore` remain the persistence and retry owners.
There is no second migration journal, automatic copier registration or authority
change. The installed fixture verifies the existing lineage format's stored-map
round trip and detects injected native-value drift; host orchestration remains
unqualified until its own complete workflow passes.

## Source-claim custody

`agency_commercial_contacts.source_claim_history` retains the reviewed source
claim set, including pending claims with contact ID zero. It preserves opaque
source keys, raw claim text, original timestamps and row order. Hash identities
keep case, Unicode and trailing-space differences distinct even on databases
whose default collation would compare those keys as equal. Bound claims pin the
native root kind and UUID; missing, ambiguous, replaced or cross-tenant roots
refuse access.

The default guard refuses. A qualified copier must authorize the current private
source review and source-to-native tenant binding, and hold all source and target
writers excluded through its outer copy transaction. Restoration requires that
transaction. Exact retries write no duplicate evidence; conflicting retries,
authorization/evidence callback drift and lost transaction boundaries refuse.
Required evidence uses the same connection, and errors must abort the outer copy.
The read path reconstructs claims from stored rows and rechecks root bindings.
Pending-only records also block routine uninstall. The update hook creates empty
custody storage without copying source records or changing authority.

The focused installed-storage fixture combines the native root reader, commerce
history and claim reader to reconstruct the exact source envelope with its
reviewed user bindings. `ContactHistoryTest` proves joint root/commerce/claim
empty/exact fencing and inverse/lineage helpers. Neither qualifies a live
host's writer exclusion, durable LineageStore custody, provider commands or
authority cutover.

## Capability planning

See the [capability plan](../../../../docs/CAPABILITY_PLAN.md) for the complete
domain scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change current storage or service ownership.
