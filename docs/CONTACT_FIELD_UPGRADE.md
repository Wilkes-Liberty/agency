# Contact source field upgrades

Commercial Contacts requires Address and the contributed Telephone 2 module.
Require `drupal/telephone:^2.0` with a current, audited phone library. Telephone 2
validates field items directly and replaces the separate Telephone Validation
package. Leave validation enabled for new contact fields.

Before updating an existing site, inventory all consumers of the retired module.
Back up configuration and data together and rehearse on a private copy. Keep the
old settings available for Telephone's configuration migration. Check country
rules, existing forms and validation separately. Stop if any enabled module
still requires the retired extension or the storage layout is unrecognized.

The native contact update covers the Agency contact base and revision tables.
Other hosts must call `ContactFieldUpgrade::apply()` in their own update hook
with their entity ID, provider and current field definitions. Telephone's
configurable field updates do not migrate shared base fields. A single-column
Telephone 1 field becomes a value and a nullable E.164 column. Existing rows
retain the original value without inferring normalized data. New saves use
the provider's normalization. Verify historical digests before resuming writes.

Conversion requires PostgreSQL transactional DDL. Other database drivers refuse
before mutation; this is separate from the package's supported Drupal/PHP
versions. The converter takes exclusive locks on the source base and revision
tables, reads the actual mapped column names, and preserves current and historical
values exactly, including NULL, empty strings and surrounding whitespace.
IDs, UUIDs and revision selections are unchanged. Hosts should schedule the
update during their usual backed-up maintenance window because the table lock
temporarily excludes readers and writers.

A failed replacement rolls back schema, values and installed-definition metadata.
The adapter refreshes state and definition caches before permitting a retry.
An enclosing transaction is refused before conversion. A deferred commit failure
preserves its original cause, failed callbacks and connection reuse; it cannot
return a successful receipt from a savepoint that an outer caller could undo.
Drupal's normal deleted-field cleanup owns the retired definition's temporary
storage; this helper does not purge historical data or reconstruct lost values
from an earlier defective update. It is not a contact partition or authority
cutover mechanism.

The integration proof uses actual entity schema and database-backed definition
metadata. It covers typed fields/widgets, repeat updates, exact current/revision
preservation, unreviewed type refusal, failed installation/retry and an independent
writer lock. PostgreSQL-specific cases must execute on the 10.6, 11.3 and 11.4
PostgreSQL lanes, with explicit commit rejection exercised on 11.3 and 11.4;
other drivers also prove that conversion refusal leaves source values intact.

## Reversing a reviewed transfer

Keep each source layout with its reviewed mapping. A single-column source has
only `value`. A two-column source must supply both `e164` and `value` for each
present item, even when a property is null. An all-null SQL field represents
an empty list at the source boundary. Do not derive a historical normalized
number from current formatting rules.

The organization history update adds a nullable normalized value and a
presence flag. Old revisions have no normalized property. The flag distinguishes
those revisions from a newer item whose normalized property is explicitly null.
For a person copied from the old layout, inverse reconstruction refuses a
non-null normalized number that was absent at review.
