# Agency 1.0.0-alpha14 — commercial read and request owners

This candidate integrates bounded hygiene review, tool sessions, private search
and scoped tool queries on the alpha13 release baseline. It includes the reviewed
hygiene integration #166, tool-session #168, private-search #169 and the scoped
query source at `45772630421f44bc4bbb473e3bc85a64dedb6e39`.
It compiles all four corresponding changelog fragments.

## Included behavior

- Bounded hygiene review preserves current profiles, queue age, backoff and
  exclusive review execution. Queue construction uses an AND root so a caller's
  scope cannot be widened by OR predicates.
- ToolSession owns current credential checks, request exclusion, persistent
  budgets, fixed projections and required transaction evidence. Nested create
  fields use the established tool allowlists; post-lock credential and budget
  denials record required evidence. Deferred commit failure rolls back before
  returning, and enclosing transactions are refused.
- PrivateRecordSearch bounds candidate work and pages, compares every indexed
  property with current authorized metadata, ignores duplicate keys and counts
  visible pages after access checks. It refuses oversized provider batches and
  authorization withdrawal, and does not return raw totals or facets.
- ToolRecordQueries applies assigned-owner and prospect scope to opportunity
  lists, reloads unique current client profiles for private checklists and
  refuses credential or assignment changes before returning. Checklist output
  contains field names and review booleans, never private billing values.

Hosts retain installed storage and source mappings, current credentials and
field-access policy, provider transport, locks and required local evidence.
Fresh authority adapters must invalidate both relevant entity caches before
reloading persisted facts. These explicit compositions do not activate a
provider, migrate identities or transfer existing record authority.

See [hygiene](COMMERCIAL_HYGIENE.md),
[tool sessions](COMMERCIAL_TOOL_SESSION.md),
[private search](PRIVATE_RECORD_SEARCH.md) and
[scoped queries](TOOL_RECORD_QUERIES.md). Behavior record:
[commercial workflows](https://www.drupal.org/project/agency/issues/3637787).

## Verification and adoption

Focused portable qualification passes hygiene 6/115, sessions 7/85, private
search 6/43 and scoped queries 6/48 on PostgreSQL 10.6 and 11.4. On MySQL 11.4,
hygiene executes five/111, sessions five/76, search six/43 and scoped queries
six/48; three database-specific tests are explicitly skipped. Standards and
focused static analysis pass. The retained host Pipeline suite passes 41 tests /
1,281 assertions, and ten search cases / 145 assertions include a real local
search engine. Persisted source edits and account blocking reproduced stale
search disclosures before the host adapter corrections.

These focused results do not replace the complete matrix or archive acceptance.
All six supported core/database lanes, attribution, standards, changelog and
review gates must pass on the final prep commit. Tag that exact commit, compare
the downloaded Composer archive with it, and qualify all host callers before
changing the host dependency. Production acceptance remains separate.

This alpha does not complete extraction or implement invoice issuance. Agency
owns invoice lifecycle; Moneta and replaceable engines execute and settle
payments. Remaining provider qualification and ownership review stay explicit.
