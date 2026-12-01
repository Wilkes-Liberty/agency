# Agency 1.0.0-alpha10 — release preparation

This candidate corrects two commercial adapter regressions in alpha9. It
preserves existing host workflows without changing storage authority.

Inventory date: 2026-11-30. Source candidate:
`a722de4d1d1cf3a1f806389bd9ecec135e7599b2`.
The previous tag is `1.0.0-alpha9` at
`743352062df61893a86812c493b09e6b41bf8753`.

## Corrections since alpha9

- PipelineTransitions permits reasoned backward active-stage corrections.
  It retains current authorization, revision checks, transactional evidence,
  same-stage refusal, the next-forward-exit limit and the won boundary.
- InquiryDrafts completes an unmatched `activity_on_linked_only` submission
  without creating commercial records. A durable skipped receipt prevents
  later contacts or policy changes from drafting that completed source.
  Claim adapters return null for no match or hint and throw on operational
  failure; failures still roll back and remain retryable.

Behavior tracking: [commercial workflows](https://www.drupal.org/project/agency/issues/3637787).
The compiled change is in [CHANGELOG.md](../CHANGELOG.md).

## Adoption and verification

No additional schema is introduced. Preserve alpha9's activity receipt-table
prerequisite, explicit authorization/evidence adapters and transaction connection.
See [pipeline and activity adapters](PIPELINE_WRITES.md).

Both regressions were reproduced on the prior package using real PostgreSQL
storage. The corrected full pipeline suite passes 14 tests / 175 assertions
and the inquiry draft suite passes 11 / 277 on Drupal 10.6 and 11.4. The
actual host pipeline and intake outbox reproductions also pass with the
corrected candidate. These local results do not replace release qualification:
all six supported Drupal/core and database lanes, standards, static analysis,
changelog and attribution checks must pass on the preparation commit.
PostgreSQL-specific cases must execute on PostgreSQL and are explicitly
excluded on MySQL.

Use the exact released version and verify its source reference against the tag.
Publication, artifact installation and host acceptance are separate operations.
This is an alpha package, not a completed extraction. Host identity, protected
files, evidence, payment and provider transport integrations retain their own
boundaries; enabling Agency does not transfer their authority.
