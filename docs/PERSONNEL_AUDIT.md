# Personnel audit collection

`agency_workforce/Audit/PersonnelAccessAuditor` ports the existing personnel
read and role-change collector. Field Guard remains the access authority and
Audit Chain remains the independent signed-evidence provider. The collector's
field-access adapter must return a neutral access result; collection never
changes a permit or denial.

A host supplies the Field Guard map, host-chain walker and explicit permission
checker, the signed logger, request stack, flood backend, database connection
and diagnostic logger. Its thin subclass declares `AUDITED_PERMISSIONS` and
resolves personnel subjects through `uidFromHop()` and `isSubjectRoot()`.
The default only recognizes User identity; arbitrary entity authorship is not
a personnel relationship. Keep host permission IDs, Profile bundle policy and
retention configuration in the adapter. No new role, field map, personnel
storage authority or hook subscription is installed by this class.

Allowed and denied reads are buffered separately and union field names once per
actor and subject. They exclude field values, names, mailboxes, filenames and
credentials. Definition-only and unguarded access produce no event. Edit-form
value access is a read. Denied events retain the existing bounded flood policy;
a signing-key or flood-backend outage leaves the original access verdict intact
and reports the append failure. This collector is observational and is not a
replacement for mandatory transactional write/delete evidence.

The Kernel proof ports the existing collector cases using actual Field Guard,
entity storage and signed Audit Chain rows with a synthetic subject adapter.
It covers deduplication, deny separation, field-name union, subject identity,
key outage, definition/base-field access, edit reads and role grant/revoke.
The denied-read limit is also exercised with a non-SQL flood backend and no
local flood table; only the database backend requires that local relation.
Host Profile storage, existing service aliases and installed-role ceremony are
also verified against the consuming adapter. Source history is not re-chained,
and no file or person data is copied as part of this change.
