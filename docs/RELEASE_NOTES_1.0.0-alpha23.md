# Agency 1.0.0-alpha23

This prerelease adds complete commercial storage custody for account issuance
requests and reservations, operating cursors and runs, billing instructions,
dispatch state and reviews, and intake request outcomes.

The eight native stores retain original values and opaque text bytes. A guarded
copy accepts an empty target or verifies a complete identical prior copy;
partial or changed custody refuses. Evidence failure rolls back the helper's
writes. Required caller guards qualify source relationships, authorization,
writer exclusion and the enclosing transaction. Installation and update 10005
create empty stores, and populated custody prevents routine uninstall.

The existing account issuance/copy case passes 1 test / 25 assertions on Drupal
10.6 and 11.4 with PostgreSQL and current Drupal with MySQL. The combined
installation/retention run had one fixture-length error; the corrected affected
case passes 1 test / 12 assertions, with the other 29 cases passing in the
original run. Changed-file standards, static analysis including install hooks,
and independent source review pass.

The composed host participant passes focused account issuance, billing custody
and whole-transaction checks, including a second authorized operator's exact
retry. Storage custody does not allocate serials, execute instructions, renew
leases, enable ordinary native writers or transfer authority. Caller adoption,
serial allocation, production writer exclusion and full provider/recovery
qualification remain separate work.

Canonical record: [commercial extraction](https://www.drupal.org/project/agency/issues/3637787).
See [CRM transfer](CRM_TRANSFER.md).
