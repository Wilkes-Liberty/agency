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

Explicitly composed native commands can create and edit person contacts,
organization contacts and opportunities, append or correct activities, and move
opportunities through qualified stages. They retain current authorization,
ordered contact references, selected history and required transactional evidence.
Stage movement commits its required activity in the same transaction. Activity
retries preserve the original input receipt and recheck current access.

Focused qualification covers three commercial cases with 61 assertions on the
oldest supported Drupal branch with PostgreSQL, plus the account case with 45
assertions on current Drupal with MySQL. The composed host account, billing and
scheduler journeys pass three cases with 76 assertions. Pipeline projection
qualification passes 163 assertions on both the PostgreSQL floor and current
MySQL, and the composed host pipeline case passes 119 assertions. Changed-file
standards, package static analysis and independent findings reviews pass.

The installed native contact, organization, opportunity and activity/stage
journeys also pass on PostgreSQL and MySQL, including permission refusals,
stale revisions, callback changes, retained history and rollback. These package
results do not establish an installation's complete provider qualification.

Conversion and client-link commands, host caller transfer, explicit installation
enrollment, production writer exclusion, complete provider qualification and
authority transfer remain separate work. Native writers refuse by default;
this release does not activate an installation's native authority.

Canonical record: [commercial extraction](https://www.drupal.org/project/agency/issues/3637787).
See [CRM transfer](CRM_TRANSFER.md).
