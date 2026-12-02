# Agency 1.0.0-alpha22 — release preparation

This candidate adds native opportunity/activity values, guarded history transfer
and original activity retry receipts. It follows alpha21 preparation
`99e25f06cf43571deb534bac4c4247c5f2893678` and includes reviewed source through
`aca8241cce9981a89047458c0ce3ce1a3a7d0496`.

Native pipeline storage preserves ordered person/organization references,
provider identities, revision authors and logs, full activity text and signed
64-bit occurrence seconds. Installed-data updates preserve existing
values and leave newly introduced values empty.

Guarded preflight, complete history copying and retained per-root lineage allow
independent reconstruction from actual current and historical SQL rows. Exact
readback refuses missing, extra, changed or misbound rows and callback changes,
using current locking reads even when the connection has an older snapshot.
Original actor-scoped activity request
keys and input fingerprints have native retained custody; missing historical
receipts are not guessed from current activity values.

The final existing pipeline case passes 163 assertions on Drupal 10.6 and 11.4
with PostgreSQL, and Drupal 11.4 with MySQL. Retention checks pass 19 tests /
241 assertions; commercial install and scaffold checks pass 6 tests /
261 assertions. Changed-file standards, static analysis, Composer validation and
independent findings review pass. Every included source change passed the six
required compatibility lanes. Final preparation checks and actual archive
comparison must pass before tagging.

These helpers require qualified caller guards, transactional evidence and
all-writer exclusion. They do not enable native business writers or transfer
authority. Other commercial state, caller adoption, serial allocation and full
provider/recovery qualification remain separate work. Installation does not copy
host data, execute billing instructions or make a production readiness claim.

Canonical record: [commercial extraction](https://www.drupal.org/project/agency/issues/3637787).
See [CRM transfer](CRM_TRANSFER.md).
