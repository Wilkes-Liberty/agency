---
section: Changed
---
Finish the Drupal 11.4 floor raise. Agency modules share one transaction
boundary, `Drupal\agency\Storage\TransactionBoundary`, instead of module
copies. Core-version branches for retired cores and annotations duplicated by
attributes are removed. The unused per-module committer services
(`agency_proposal.committer`, `agency_campaign.committer`,
`agency_expense.committer`, `agency_roster.committer` and
`agency_credential.committer`) are removed; `agency_workforce.committer`
remains replaceable. Composer now suggests the projects that submodules need,
the README documents per-module installation, and release archives leave out
repository tooling. CI refuses new retired-core support claims, analyses
`agency_host` with a PHPStan baseline and checks deprecated API use against the
Drupal 11.x development branch. Drupal.org issue #3648858.
