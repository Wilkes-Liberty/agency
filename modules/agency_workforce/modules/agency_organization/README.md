# Agency Organizations

An optional workforce capability owns the revisionable `agency_organization`
root. Enable it separately when a host is ready to qualify organization
storage. Existing workforce invitation and profile installations do not gain
this dependency merely by updating the package.

Installation creates empty private storage. Generic entity access and
access-checked queries are denied, including administrator accounts. The
module has no routes, forms, Views or transport. Display name, legal name and
kind may remain absent. The default visibility is private; administrative
active status grants no relationship, membership or commercial authority.
A CRM source label is never an automatic public organization name.

Every ordinary save uses `SharedIdentityStorage` in the `crm_contacts` space
and requires both current `crm` authority and a qualified
`agency_organization.write_guard`. The default guard refuses all writes.
Hosts must enroll every source, contact and organization writer and every ID
and revision table in the shared allocator before enabling a domain writer.
The default allocator has no qualified spaces. New revisions retain history;
explicit identities, stale revisions, ordinary restoration and deletion refuse.
The root and revision tables also block routine module uninstall when populated.

A qualified guard must bind the exact in-flight object to the current actor,
tenant and operation, enforce immutable identity and fields, and require
same-transaction evidence. The installed test's synthetic guard demonstrates
the storage boundary, not a production authorization implementation.

The person-shaped commercial root, private typed Organization commerce
component, historical copier and business create/archive commands remain
separate work. This module does not migrate any source population or enable
Discovery participation. Historical copying must preserve original root and
revision identifiers under the migration fence; ordinary creation cannot stand
in for that path.

## Capability planning

See the [capability plan](../../../../docs/CAPABILITY_PLAN.md) for the complete
domain scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change current storage or service ownership.
