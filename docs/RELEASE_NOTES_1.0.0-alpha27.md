# Agency 1.0.0-alpha27

This prerelease adds a native time history importer for sites moving existing
engagement time into Agency.

## Time history import

The importer writes preflighted native time history while a migration cutover
fence is active. It keeps each selected revision and verifies exact
identities, revision fields, tenant ownership and history against the
preflighted mapping. It runs only on the cutover's own database connection and
cannot be reentered.

The host site still owns field mapping, source custody, lineage and inverse
proof. Outside an import, saving and restoring time records remain restricted
to their authorized commands.

## Upgrade

There are no database updates in this release, and the requirements are the
same as 1.0.0-alpha26.

Canonical record: [engagement time extraction](https://www.drupal.org/project/agency/issues/3637791).
The full list of changes is in [CHANGELOG.md](../CHANGELOG.md).
