# Contact source field upgrades

Commercial Contacts requires Address and the contributed Telephone 2 module.
Require `drupal/telephone:^2.0` with a current, audited phone library. Telephone 2
replaces the separate Telephone Validation package.

## Phone input and validation

Agency, not Telephone's strict E.164 check, decides what phone input is
accepted. The policy is the `agency_commercial.phone` configuration, set at
Configuration > Regional and language > Agency contact phones when Agency
Contact Phone Review is enabled, or in configuration directly.

- **Region.** A number typed without a country code, such as `(202) 555-0143`,
  is read in this region. Leave it empty to use the site's default country.
  When the site has none, the United States is used. Only regions with a
  telephone calling code are accepted, so a value such as `AQ` fails
  configuration validation. The region is read at save time, so a change
  applies to the next save without a cache rebuild.
- **One rule.** `PhoneNormalizer` (`agency_commercial.phone_normalizer`) decides
  whether a phone can be read. A number is readable when it parses in the
  region and has a possible length for its country. Input checks, contact
  saves, the E.164 backfill and organization commerce writes all use it.
- **Interactive input.** Native contact writes check a phone only when the write
  creates it or changes it. Any common format is accepted and kept as typed.
  Agency stores the normalized E.164 number beside it. Only input that cannot
  be read as a phone number is refused, with an example from the phone region,
  such as "Enter a phone number such as +1 201-555-0123." Turning the check off
  accepts any text, but text that cannot be read is still stored without an
  E.164 number.
- **Stored E.164.** Every save recomputes the E.164 number from the stored
  value with the same rule. A value that cannot be read, such as `123`, keeps
  an empty E.164 column, so it stays on the review list after unrelated edits.
  Telephone's own field item would store `+1123` for it; Agency contact phones
  use their own item class with the same field type and columns.
- **Transfers and restoration.** Source transfer and history restoration write
  rows directly and never run entity validation. They keep values exactly as
  received. A phone that cannot be read keeps an empty E.164 column.
- **Fail closed.** Every entity save of a contact passes the native write guard,
  which validates. No user-settable flag, permission or option skips the check.
  The only exemption is the transfer and restoration code, which writes rows
  directly.
- **Review.** Phone review works without custom code once the installation
  tenant resolves (see below).
  - *Status report.* Anyone who can see the status report sees counts for the
    installation tenant: phones that cannot be read and need review, and,
    separately, phones that can be read but have no E.164 number yet. It shows
    no values or contact identifiers. When no tenant resolves, the row says why
    and links to the installation tenant setting.
  - *Report.* Reports > Agency contact phones needing review
    (`/admin/reports/agency-contact-phones`), from the optional Agency Contact
    Phone Review module, lists the tenant's phones without an E.164 number:
    the value as stored, whether it can be derived or cannot be read, and the
    contact UUID. The UUID links to the site's contact edit screen when the
    site provides `ContactEditLinkResolverInterface`. The page shows the total
    and links to the CSV and JSON exports.
  - *Access.* The report and exports need the restricted
    `review agency contact phones` permission and a tenant grant from
    `agency_commercial_contacts.phone_review_grant`. The default grant,
    `TenantPhoneReviewGrant`, gives a permission holder the installation
    tenant, and nothing when the tenant is ambiguous. A host with its own
    tenant grants replaces that service, for example in a service provider's
    `alter()`.
  - *Fixing one.* Contacts are private records with no edit form of their own.
    Re-enter the number, with its country code if needed, wherever your site
    edits contacts. That save goes through the Agency contact update command,
    which checks the number and stores its normalized form, and the contact
    leaves the list.
- **Deriving missing numbers.** Transfers can write a readable number without
  its E.164 form. Cron queues a sweep (`agency_contact_phone_derivation`) when
  such phones, or the phone region, have changed since the last sweep. A
  failed batch is logged and ends that sweep instead of retrying every cron. It runs in batches of 200
  contacts with the same rules and ledger as update 10006. From the command
  line, `drush agency:contact-phones:derive` does the same at once, and running
  it again derives nothing new. `drush agency:contact-phones:report` prints the
  counts and lists the phones that cannot be read (`--all` adds the derivable
  ones, `--tenant` picks a tenant, `--format=csv` exports).
- **Index.** Contacts are indexed on `(tenant_uuid, phone__e164)`. Update 11001
  of Commercial Contacts adds the index to existing sites.

## Installation tenant, edit links and exports

- **Installation tenant.** `agency.settings:installation_tenant` names the
  tenant this site serves. Set it at Configuration > System > Agency
  installation tenant, with the restricted `administer agency installation
  tenant` permission, or in configuration. The `agency.tenant_context` service
  (`TenantContextInterface`) returns that tenant. When none is set, it returns
  the only tenant named by Agency records, found through services tagged
  `agency.tenant_source`. When records name several tenants, or none, it
  returns NULL and tenant-wide tools stay unavailable. A host that serves
  several tenants replaces the service.
- **Edit links.** A site that edits contacts in its own screen can replace
  `agency_commercial_contacts.contact_edit_link`
  (`ContactEditLinkResolverInterface`) to return that screen's URL. The default
  returns none.
- **Exports.** `/admin/reports/agency-contact-phones/export/csv` and `.../json`
  export the review list for the granted tenant, with the contact UUID and the
  phone as stored. They require the same permission and tenant grant as the
  report. Each export is logged with its format and row count, never its
  values. In CSV, a value that starts with `=`, `+`, `-` or `@` gets a leading
  apostrophe so spreadsheets show it as text; JSON has the exact values.

## Storage conversion

The native contact updates cover the Agency contact base and revision tables.
Other hosts call `ContactFieldUpgrade::apply()` in their own update hook with
their entity ID, provider and current field definitions. Telephone's
configurable-field updates do not migrate shared base fields. A single-column
string or Telephone 1 field becomes a value column and a nullable E.164 column.

Conversion works on every supported database driver. CI runs the
`agency_phone_storage` test group on SQLite and MariaDB, and the full suite on
MySQL 8.0 and PostgreSQL 16. Values are compared,
keyed by entity and revision ID, before and after, including NULL, empty
strings and surrounding whitespace. IDs, UUIDs and revision selections are
unchanged.

- **PostgreSQL** converts in one transaction under exclusive locks on the base
  and revision tables. Schedule the update in a backed-up maintenance window,
  because the lock briefly excludes readers and writers.
- **MySQL, MariaDB and SQLite** cannot roll back DDL. They rename the stored
  column in place, add the E.164 column and record the new definition. Each
  step checks the physical state first, so an interrupted run resumes on the
  next `drush updatedb`.

After conversion, update 10006 fills the E.164 number of each contact's
current revision when the stored value can be read. It runs in batches of 200
contacts. Older revisions and the stored values are not changed. Each derived
number is written to `agency_contact_phone_derivation`. History projection then
reverts exactly that value to the recorded NULL, so lineage proofs still match
the source.

## Retiring Telephone Validation

After the Composer update, `telephone_validation` stays in `core.extension`
with no code. Neither Telephone 2 nor core removes it. The post-update
`agency_commercial_contacts_post_update_retire_telephone_validation` removes
the entry only when all of these hold:

- the module's code is absent;
- Telephone 2 is installed;
- no installed module still depends on it.

If Telephone's settings migration has not run yet, the post-update runs it
first. Otherwise it leaves the entry in place and logs why.

update.php checks requirements before it runs any update, and core reports the
missing module as an error. When that module is the only missing one and every
guard holds, Agency lowers the error to a warning that explains the step, and
update.php can continue. Any other missing module keeps core's error.
`drush updatedb -y` does the same without a prompt.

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
writer lock. PostgreSQL-specific cases must execute on the 11.4 and 11.5 PostgreSQL
lanes, including explicit commit rejection where supported;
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
