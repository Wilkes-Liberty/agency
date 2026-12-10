# Agency 1.0.0-alpha26

This prerelease extends native engagement time. It adds assignment renewal,
timer recovery, draft edit history, civil-week submission, retained amendments
to accepted time, bounded reads, and hourly invoice drafts. It also fixes the
private invitation SMTP qualification.

Field Guard 1.3.12 is now required. Configured field policy is applied to
complete private projections and to changed business fields, and it depends on
the base-field entity context that Field Guard 1.3.12 provides.

## Assignments

Withdrawn assignments can be renewed as revision-checked offers. A renewed
offer needs fresh acceptance from the participant and keeps its identity and
history. A participant can discover their own assignment offers through a
bounded read that grants no recording or review access.

Imported assignment authority that is explicitly proven is kept separate from
voluntary acceptance. Retained grants stay limited to their original work and
capability and are rechecked through commit. Ordinary offers cannot create
imported authority.

## Timers and drafts

Timers can be stopped and switched atomically, and drafts can be recovered
under a separate authorization. Timezone provenance is explicit. Anomalous raw
intervals are retained and do not create time. Timing stopped by a revocation
is kept apart from an explicit discard.

Private time can be copied, split, moved and undone, with revisioned edit
history and current assignment checks.

## Submission, review and amendments

Submission by civil week is available, with private return reasons and
resubmission under the same identity. Existing instant-period submissions keep
their meaning.

Proposed corrections to accepted time are retained for separate review. Prior
entry and document history is preserved. A reviewer can discover pending
amendments under a current engagement reviewer assignment; self-review is
excluded.

## Reads, statements and invoices

Bounded native reads cover engagements, assignments, submissions and timers,
with explicit coordinator, contributor and reviewer scopes. Approved time can
be projected for statement publication and invoice preparation under the
explicit commercial permission and a current non-self reviewer assignment.

Hourly invoice drafts are immutable and reference exact approved entry
revisions with exclusive claims. Invoice drafts have no payment or paid
transition. Issued statements are listed through a bounded engagement index.

An installation can validate supplemental command context before commit and
can freeze document presentation inside the native command transaction.

## Upgrade

Run database updates. `agency_engagement` adds updates 11005 to 11011:

- 11005 installs empty draft edit history.
- 11006 adds timer provenance fields.
- 11007 adds civil-week metadata.
- 11008 installs empty retained amendment storage.
- 11009 adds nullable authority provenance.
- 11010 installs empty invoice and claim stores.
- 11011 indexes existing native statement membership.

The updates do not adopt pre-existing tables, infer historical consent or
civil weeks, or rewrite existing time history. An update refuses when it finds
pre-existing storage without qualified ownership.

## Fixed

Private invitation SMTP qualification is preserved across the supported SMTP
configuration layouts. Debug logging and advanced transport overrides are
refused.

Canonical record: [engagement time extraction](https://www.drupal.org/project/agency/issues/3637791).
The full list of changes is in [CHANGELOG.md](../CHANGELOG.md).
