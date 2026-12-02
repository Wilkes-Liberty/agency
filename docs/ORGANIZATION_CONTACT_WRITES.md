# Organization contact commands

Status: optional command implementation; no default writer is enabled.

An organization-shaped commercial contact consists of one workforce
Organization root and a private commerce component in the same revision
lineage. An ordinary edit must create one root revision and append its matching
commerce revision in the same database transaction. Neither part may commit
without the other and their required evidence.

Root authorization and private commerce authorization remain independent.
Commercial labels, email, address and source attribution stay in the private
component. A commercial label never automatically becomes a shareable display
name or legal name. Explicit root edits use a separate allowlist. Creating a
contact does not grant membership, Discovery participation or client access.

Required failure cases before implementation:

- Direct root saves and component appends outside an exact command refuse.
- Root access without private commerce access, foreign tenants, inactive or
  changed actor/owner identities and stale selected revisions refuse.
- A missing selected component, mismatched root/component revision, merge
  tombstone or changed immutable binding refuses an ordinary update.
- Email normalization, protected conversion fields and original intake
  attribution retain the same commercial rules as person-shaped contacts.
- Root save, component append, evidence or caller rollback failure removes all
  new rows and identity reservations together; earlier history stays intact.
- Callback scope replacement, reentry and late object or SQL mutations refuse.
  Final verification reads actual stored rows without entity-load callbacks and
  preserves text bytes when normalizing database scalar types.
- Unknown storage, a different connection or incomplete shared allocation
  enrollment refuses. Post-commit cleanup cannot turn success into a false
  failure that invites a duplicate creation.

Reuse the qualified native command transaction and row-verification behavior
instead of maintaining a separate copy. Reuse commercial invariants against a
locked private-component snapshot. Root and component evidence adapters must
share the supplied connection, must not commit it, and must not perform external
effects. No default service, production writer fence or authority activation is
part of this implementation. Installed workflow qualification must identify its
synthetic policy and fencing fixtures explicitly.

Composition installs the same `OrganizationRecords` instance as the command
service and `agency_organization.write_guard`. `create(rootValues,
commerceValues)` and `update(id, currentRevision, rootValues, commerceValues)`
keep their field allowlists separate. Root values cover display/legal names,
kind, status and visibility; private values cover the commercial label,
organization name, email, telephone, address, owner, source and contact
restriction. Tenant and actor identities come from trusted composition.

Root and commerce policies receive their respective record, the current actor
and trusted command mode. Required evidence receives both records, the actor
and operation after their shared revision is stored. It must write local
transactional evidence, never send messages or commit the connection. The
commercial record passed to these adapters is a private field projection: it
must never be saved or resolved as another contact root. Validation uses a fresh
copy of that projection; existing immutable values remain checked against the
locked prior component. An unchanged client binding is separately verified by
ID and UUID so ordinary edits preserve inaccessible or inactive client accounts
without granting access to them. Missing or replaced client identities refuse.

`NativeCommandScope` and `NativeRecordStorage` live in the commercial base
module and are shared with person-contact commands. They check the original transaction, exact shared-storage connection,
callback object changes and actual stored values. Final checks cover the newly
saved root/component, their selected predecessor and current identity bindings.
They do not replace the obligation to qualify adapters or prevent arbitrary SQL
changes to unrelated records. The component retains its previous language code;
it does not infer one from the language-neutral Organization root.

Installed workflow qualification exercises separate policy denial, stale edits,
email normalization, unchanged inaccessible clients, retained history, evidence
failure, caller rollback, late object/SQL mutations, partial merge bindings and
missing components. The shared person-command regression covers transaction
replacement and post-commit cleanup behavior. These fixtures do not establish
production writer exclusion, native pipeline commands or complete CRM provider
acceptance.
