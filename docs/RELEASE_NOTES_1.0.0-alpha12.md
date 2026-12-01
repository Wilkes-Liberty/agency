# Agency 1.0.0-alpha12 — release preparation

This candidate adds mapped receipt-derived records, commercial reviews and
one-off billing instructions. It follows alpha11 at
`4c42633b5587e8cfe5e3155aaa991810ff5bbca7`.

Inventory date: 2026-12-01. Reviewed source integration:
`3308a99027dbb4e445a12f7b53433b584fce7975` (#156), merged as
`1b8215352ee90e9640aa3e4df956051565d08d68`. It includes #150, #152, #154 and #155.

## Included changes

- InquiryDraftRecords applies bounded receipt-derived drafts, exact contact
  claims, original and monotonic attribution, current owner eligibility and
  guarded persistence. Provider-specific metadata remains an adapter.
- BillingReviews owns append-only decisions, current evidence and reviewer
  checks, exact replay identity, outage-safe revocation, subject-wide writer
  exclusion and required transactional evidence.
- BillingInstructions prepares and issues immutable one-off instructions with
  exact decimal money, scoped current authority and an initially held dispatch.
  Confirmation signatures bind the complete prepared command, including its
  expiry, to a server-side key. Independently checked amount bounds, current
  source evidence, exact retries and explicit transaction completion prevent
  forged confirmation, partial writes and success before a failed commit.
- Commercial transfer documentation distinguishes registered storage and
  explicitly constructed writers from refusing default services and unqualified
  storage-authority transfer.

Behavior tracking: [commercial workflows](https://www.drupal.org/project/agency/issues/3637787).
The compiled changes are in [CHANGELOG.md](../CHANGELOG.md).

## Adoption and verification

Wire mapped storage, current authorization and required evidence on the same
connection. Preserve installed identity and private-file access. See
[inquiry records](INQUIRY_DRAFT_RECORDS.md),
[billing reviews](BILLING_REVIEWS.md) and
[billing instructions](BILLING_INSTRUCTIONS.md).

Inquiry records pass seven tests / 98 assertions; billing reviews eight / 34;
billing instructions ten / 136 on both Drupal 10.6 and 11.4 PostgreSQL. Together
these are 25 tests / 268 assertions per floor. The existing host pipeline passes
38 / 1,226 against the named source candidate, including its nine billing and
instruction cases at 279 assertions. These are source qualification results;
released-archive installation must be checked separately before host adoption.

All six supported core/database lanes, standards, static analysis, changelog and
attribution checks must pass on release preparation. Verify the downloaded
Composer archive against the exact tag before adopting its classes.

No default authority is transferred. Production instruction issuance remains
closed by the existing environment policy. This release neither executes
payments nor implements merchant invoice issuance. Agency owns invoice lifecycle;
replaceable payment engines own execution and settlement. The complete
signed-document billing composition, provider-authority qualification and
merchant invoice issuance remain separate work. This is an alpha package,
not completed extraction or production acceptance.
