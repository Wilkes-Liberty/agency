# Native commercial contact writes

Status: optional command implementation; no default writer is enabled.

`ContactRecords` preserves the commercial contact's native identity
and revision history while reusing the existing commercial save rules. Trusted
installation composition supplies the tenant, current authorization, owner
eligibility and required evidence. Native storage retains its independent shared
identity allocation, current authority and writer-fence checks.

Required failure cases before implementation:

- The default guard and direct entity saves refuse, including while the command
  service is installed but no exact-object operation is active.
- Missing or inactive actors, foreign tenants, mismatched owner identities and
  changed immutable person/client bindings refuse without persistence.
- Ordinary create/update preserve email normalization, immutable intake
  attribution, merge tombstones and protected conversion fields.
- Updating a stale revision refuses; successful edits preserve earlier history.
- Required-evidence failure and caller rollback remove the business write and
  identity reservation together.
- Callbacks cannot replace the transaction, recursively reuse a write permit,
  substitute an object or leave a permit usable after the operation returns.
- Late evidence and storage callbacks cannot change actor/owner identity or
  protected fields. Empty fields are normalized by field emptiness; text bytes
  are compared strictly against callback-free reads of both stored rows.
- Storage must be the shared allocator's handler on the exact command connection.
- Post-commit cache cleanup failure is reported without turning a successful
  creation into an apparent failure that invites a duplicate retry.

Composition installs the same `ContactRecords` instance as the command service
and `agency_commercial_contacts.write_guard`. The tenant UUID comes from trusted
installation configuration. Authorization and evidence closures receive the
current actor; they must participate in the supplied database transaction and
must not perform external effects. Owner eligibility remains a current policy
supplied to `RecordValidation`. Only ordinary fields are accepted; Person and
client bindings, conversion, merge and intake attribution require their own
qualified commands. Updates require the current revision ID.

Qualification must use installed native entities and actual shared allocation,
with synthetic policy and fence fixtures identified as such. This path does not
establish pipeline commands, production writer exclusion or complete CRM
provider acceptance. Organization-shaped commands have a separate
[root and private-component contract](ORGANIZATION_CONTACT_WRITES.md).

Optional stored field properties are materialized before callback snapshots.
Validation may instantiate absent address components as null without changing
the address; an adapter adding or changing a component still refuses the write.
Sparse address creation and later label-only revision preserve the address.
