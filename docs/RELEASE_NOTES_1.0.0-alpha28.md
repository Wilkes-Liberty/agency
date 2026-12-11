# Agency 1.0.0-alpha28

This prerelease adds Agency-source inverse proof for native private-time
commands and retained amendment custody after cutover materialization.

## Native time inverse and amendment custody

Closed amendment proposals can be reconstructed and revalidated without tracker
keys. Retained `agency_time_command` digests and minimized receipts prove
exact command input and result equality for inverse qualification and exact
retries.

When cutover materialization advances the accepted entry head past an imported
`retained_source` pin, amendment reads keep retained-history custody against
that pin and refuse non-accepted materialization heads.

Host sites still own tracker restore, field mapping and production cutover
authority. This release does not finish host transfer.

## Upgrade

There are no database updates in this release, and the requirements are the
same as 1.0.0-alpha27.

Canonical record: [engagement time extraction](https://www.drupal.org/project/agency/issues/3637791).
The full list of changes is in [CHANGELOG.md](../CHANGELOG.md).
