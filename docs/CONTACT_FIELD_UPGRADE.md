# Contact source field upgrades

`ContactFieldDefinitions::build()` supplies the existing revisioned business
email, telephone and address fields, their form widgets and the Telephone
constraint. It registers no entity type and transfers no contact authority.
Install Address, core Telephone and the separate Telephone Validation module.
For a fresh Composer host, require `drupal/telephone:^1.0.1` together with
`drupal/telephone_validation:^2.6`. Telephone 2.0 satisfies the latter
constraint through Composer replacement without installing the module that
Commercial Contacts declares. Keep the existing pair until migration to
the combined provider has been qualified.

`ContactFieldUpgrade` is called by a host's existing update hook with its entity
type, field provider and current definitions. Missing phone/address fields are
installed; already-current definitions are a no-op. The only accepted type
conversion is a revisioned, single-value string phone to telephone in shared
storage on a nontranslatable revisioned entity.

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
