# Agency 1.0.0-alpha17 — release preparation

This candidate moves client approval, suspension, denial-evidence recovery and
notification persistence behind mapped journals. It follows alpha16 at
`071cd53d6aab81c13761ee62319447b8798ce198`.

Inventory date: 2026-12-01. Candidate source tip:
`5e32590ebaf95bd814431eddd4a9ef0fdae4e7d7`. Approval #180, denial recovery #181
and notification #182 are merged on the default branch.

## Included changes

- Preserve submission, separate approval revisions, terminal-grant reapproval,
  known pre-dispatch retries and current approval validation. Host authority,
  original approver eligibility, expiry and material context are rechecked.
- Suspend requests and recover bounded denial-evidence intents without sending,
  restoring access or replacing immutable denial attribution. Current locking
  reads preserve the pending marker while independently committed work remains.
- Record authenticated capture, operator transport observations and synchronous
  receipts with required evidence in one transaction. Preserve terminal outcomes,
  replay identities and receipts after cancellation.
- Bind initial-send completion to its original revision, worker fence, generation
  and exact queued outbox IDs captured before the effect. Late receipts cannot
  complete replacement approvals, later workers or unrelated queued work.

Canonical behavior record:
[client access](https://www.drupal.org/project/agency/issues/3637790).
See the compiled [changelog](../CHANGELOG.md) and
[engagement module](../modules/agency_engagement/README.md).

## Qualification and adoption

Failure modes preceded the portable SQL tests. Approval qualification passes ten
cases with 89 assertions on PostgreSQL Drupal 10.6/11.4 and 86 on MySQL Drupal
11.4. Denial recovery collects 17 cases with 92 assertions on PostgreSQL (one
explicit InnoDB-only skip) and 100 on MySQL. Notification qualification passes
ten cases and 74 assertions on those same local lanes. Review findings for
approval expiry, stale denial snapshots and late receipts were reproduced and
corrected. PHP standards and static analysis pass.

The corrected composed retained host suite passes 165 collected cases and 3,205
assertions, with four external cases skipped there. The separate external suite
passes all four cases and 94 assertions without skips against a fresh disposable
identity service. The candidate Composer archive was also installed and passed
those full host and external suites. Its 456 selected runtime/configuration files match
the qualified source, and unrelated locked dependencies are unchanged. A fresh
minimal installed client fixture passes all 17 local request/denial checks with
external execution disabled; its unconfigured audit delivery remains pending,
so that probe is not signed-delivery or provider-transfer acceptance. The final
preparation must pass the complete supported matrix, required checks and review,
and its downloaded archive must match the qualified runtime before tagging.

The journals use explicitly mapped installed tables and host callbacks. They
install no tables, register no providers, authenticate no identity provider and
activate no host module. Identity binding, protected documents, transport and
current account/profile policy remain explicit adapters. This release does not
transfer storage authority or establish production acceptance. Agency owns
invoice creation and lifecycle; payment execution and settlement remain
replaceable engine responsibilities. These journals require no payment engine.
