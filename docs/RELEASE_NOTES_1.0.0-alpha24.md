# Agency 1.0.0-alpha24

This prerelease lets explicitly enrolled commercial writers share durable ID
streams across source and native storage. Account issuance, billing reviews and
operating-run scheduling can reserve IDs above both stores without relying on
independent database sequences. Existing writers keep their current behavior
unless the installation supplies the complete table mapping and writer fence.

Allocation and the business insert use the same database connection and enclosing
transaction. Nested conversion operations remain supported. Replacing that
transaction during a callback refuses, and rolling back the operation removes
both the reserved identity and business row. Current authority is checked before
allocation; the helper does not grant native business-write permission.

Pipeline history preflight and reconstruction also accept the known shared
identity storage handler on the exact connection. Unknown handlers still refuse.

Focused qualification covers three commercial cases with 61 assertions on the
oldest supported Drupal branch with PostgreSQL, plus the account case with 45
assertions on current Drupal with MySQL. The composed host account, billing and
scheduler journeys pass three cases with 76 assertions. Pipeline projection
qualification passes 163 assertions on both the PostgreSQL floor and current
MySQL, and the composed host pipeline case passes 119 assertions. Changed-file
standards, package static analysis and independent findings reviews pass.

Explicit installation enrollment, ordinary native business commands, production
writer exclusion, complete provider qualification and authority transfer remain
separate work. This release does not enable those operations automatically.

Canonical record: [commercial extraction](https://www.drupal.org/project/agency/issues/3637787).
See [CRM transfer](CRM_TRANSFER.md).
