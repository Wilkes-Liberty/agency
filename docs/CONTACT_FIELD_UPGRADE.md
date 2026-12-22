# Contact source field upgrades

`ContactFieldDefinitions::build()` supplies the existing revisioned business
email, telephone and address fields and their form widgets. It registers no
entity type and transfers no contact authority. The caller must install
Address and Telephone 2.x (`drupal/telephone:^2.0`), which includes the former
Telephone Validation module.

The phone field sets `validate_phone_number` to FALSE. Source values are kept
exactly as received, and Telephone 2.x would otherwise refuse values that are
not valid E.164 numbers. Telephone Validation never validated these base
fields, so this keeps the earlier behavior.

## Moving from Telephone Validation to Telephone 2.x

Telephone 2.x replaces the `drupal/telephone_validation` Composer package.
After the Composer update, the old module's code is gone but
`core.extension` still lists it. Telephone 2.x also adds a nullable `e164`
column to its field type, and its own post-update covers configurable fields
only.

`agency_commercial_contacts_update_10002()` handles both for Agency's own
contact entity:

- It removes the stale `telephone_validation` entry, only when that module's
  code is missing and Telephone 2.x is installed. Telephone's post-updates then
  migrate the old settings.
- It adds the `e164` column and index to the shared base and revision tables,
  records the current definition and fills `e164` from parseable values.
  Stored phone values are not changed.

Run `drush updatedb`. update.php checks requirements first and stops while the
stale entry exists. Without Drush, remove `telephone_validation` from
`core.extension` first, then run update.php.

A host entity built from `ContactFieldDefinitions` calls
`TelephoneStorageUpgrade::apply()` from its own update hook with its entity
type, field name and the batch sandbox. A repeat call is a no-op.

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
