# Agency 1.0.0-alpha19 — release preparation

This candidate adds native private time records and commands, atomic bulk review,
assignment revocation, immutable issued statements and mapped CRM contact merging,
exact lookup, immutable source-event claims, complete contact value definitions
and opt-in shared identity storage. It follows alpha18 preparation
`8df7e280a6ccc46a67d1e1edcd9a43b7f339d12d`. Inventory date: 2026-12-02. Qualified runtime:
`2bdd513c19fba36d794d47b7b52b81b8f12e01a5`, merged in
`3251992fbb75967d8322dc45a1bd777c0ca82169`.

## Included behavior

- Six private revisioned providers: engagements, assignments, entries, timers,
  submissions and issued statements. An explicit environment supplies current identity, permission
  and required transactional evidence. The default environment refuses.
- Explicit assignment offer and acceptance before recording or review. Current
  assignments and active work govern every read, write and retry. Generic entity
  access and persistence grant no command authority. Explicit coordinator
  revocation retains assignment history and atomically voids open timers without
  creating time. Revoked contributor and reviewer retries refuse.
- Exact integer-second entries, retained corrections, one open timer per person
  across assignments and atomic close/void behavior. Interval submissions must
  fit their actual UTC boundaries.
- Pinned submission review and atomic batches of up to 25 inspected submissions.
  Every assignment, revision and entry pin is checked before writing; a later
  conflict or evidence failure rolls back the complete batch and retry receipt.
- Retry binding includes tenant and Person. Pending entities are detached from
  shared caches, and required-evidence callbacks cannot change current records
  or retained revision history unnoticed.
- Public statement grouping and exact time-budget totals preserve source order,
  zero seconds and negative remaining balances. Private fields, duplicate entries
  and contradictory work titles refuse. Statements do not imply invoices or
  payment execution. Native issuance freezes accepted entry pins and public
  prose under a separate publishing permission and current reviewer assignment
  for every engagement; organization bindings must agree.

- Reviewed contact merges preserve identities, revision history, portal links,
  restrictive contact policy, ordered opportunity references and source claims.
  Exact retries require current authority; evidence failure rolls back the full
  merge and cached observations. Host adapters retain current operator policy
  and required evidence integration.
- Exact contact lookup preserves ambiguity and hint-only review semantics and
  refreshes current stored restrictions. It creates no contact or account and
  selects no principal. Native commercial storage remains separate.
- Immutable source-event claims retain first submitted values on retries,
  preserve caller rollback and bound private reads behind current authorization.
  Host adapters retain fresh locked submission eligibility and explicit account
  policy. A changed exact selection during contact locking refuses.
- Shared source and target ID/revision reservations require current domain
  authority, a complete trusted namespace and a qualified host writer fence.
  The opt-in SQL handler includes direct Entity API saves, retains prior
  revisions, refuses stale or caller-selected identities, and rolls back
  reservations with failed saves, including late hook errors. Defaults enroll
  no namespace or product writer.
- Complete source-compatible contact field definitions preserve original
  values, restrictions, vocabulary, widgets and read-only attribution. Hosts
  retain entity identity/revision metadata and client-selection adapters.
- Commercial edits and direct saves compare locked UUIDs and revisions with
  loaded records before writing, refusing stale MySQL snapshots and clearing
  stale caches on refusal.
- Contact claims compare the current locked exact-match set and current
  decision fields. A stale unique match or same-revision policy snapshot
  refuses; PostgreSQL ambiguity remains an unbound claim. Refusal clears
  cached contact observations before another reader can use them.
- Mapped service-request delivery owns durable duplicate protection, pending
  reconciliation and definitive-failure retry. Vendor transport, source
  eligibility and tenant mapping remain explicit host adapters.
- The existing evidence-worker recovery fixture retains its synthetic clock
  across signing-key configuration changes and deterministic filler ordering.
  Existing drain limits and health assertions remain unchanged.

The canonical behavior records are
[engagement and time](https://www.drupal.org/project/agency/issues/3637791) and
[commercial extraction](https://www.drupal.org/project/agency/issues/3637787),
with [intake](https://www.drupal.org/project/agency/issues/3637793) and
[host qualification](https://www.drupal.org/project/agency/issues/3629756)
covering the recovery fixture.
See [native time](NATIVE_TIME.md) and the compiled [changelog](../CHANGELOG.md).

## Qualification and limits

Installed native workflows pass 2 tests / 217 assertions on Drupal 10.6 and
11.4 with PostgreSQL and on Drupal 11.4 with MySQL. The cases cover stale and
unauthorized operations, late evidence rollback, callback mutation, retained
history, atomic revocation and frozen statement reads. Adjacent installation,
refusing-port and retention checks pass 3 / 86; ontology passes 12 / 382.
Source standards and static analysis pass. Existing encryption profile
annotation deprecation remains.

The downloaded combined Composer candidate matches its source and distribution
references and every tracked package file without a downstream patch. Only Agency changes
in the qualified dependency lock. The unchanged native time runtime passes 29 fresh disposable-host checks, including one exact minimized signed statement event,
retained signed entry events, chain verification, statement evidence rollback
and retained-storage removal refusal. Statement snapshot boundary checks pass
2 / 16; six existing composed statement, amendment, localized presentation and
rollback cases pass 172 assertions.

Contact merge proof passes 2 / 82 and exact lookup 1 / 27 on both PostgreSQL
floors and MySQL. Removing lookup cache refresh causes the changed-restriction
assertion to fail. Source claim proof passes 1 / 26 on both PostgreSQL floors and MySQL.
The existing composed contact workflow passes 7 / 190 against the downloaded
combined archive, including a reproduced blocked-account private-read refusal.

Shared reservation and ordinary-writer integration pass 4 cases / 107 assertions
on both PostgreSQL floors and MySQL, including current authority, collisions,
retained history and late-failure rollback. The actual combined archive passes
those same 4 / 107. Existing contact-field and upgrade cases pass 8 / 77 on
PostgreSQL 11.4 and 8 / 60 on MySQL with four PostgreSQL-specific cases skipped.
Complete field installation passes 1 / 15 on PostgreSQL 10.6, while the composed
host upgrades pass 2 / 19. No test class or CI job was added for the field move.

Commercial record guards pass the affected 32 cases / 390 assertions on
PostgreSQL; independent stale-snapshot cases pass 2 / 26 on MySQL with both
Drupal floors. Contact claims pass 4 / 60 on MySQL and 4 / 63 on PostgreSQL
10.6 and 11.4, with one existing MySQL-only case skipped there. Mapped request
delivery passes 2 / 11 across those database lanes, and the composed host
worker passes 15 / 92.

The final preparation must pass required checks and review. Its downloaded
archive must match the qualified runtime before tagging. These are synthetic
qualifications, not production acceptance or proof of protected-data transfer.

Enabling the module installs empty private stores. It does not configure a
production authority adapter or shared identity namespace, migrate existing host identifiers/history, activate
client membership or change payment engines. Protected source mappings, client
anchors and challenges, client-facing statement transport and remaining host
callers require further implementation and qualification. Existing localized rendering, PDF delivery and payment
execution remain explicit host or engine responsibilities.
