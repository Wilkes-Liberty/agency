# Agency Recruiting

This module registers career posting and application storage. Enabling it
creates no routes, forms, Views, menu links, host copiers or recruiting
authority. It does not copy host records and does not authorize staff
invitation, role provisioning or a Discovery workspace.

Posting persistence and application review remain host responsibilities. Public list and detail
rendering stay with the host. Résumé bytes stay behind File Gate; the
application row stores a File Gate UUID string only.

`ResumeAccessPolicy` is storage-free claim-scoped access and submit-path
qualification. It accepts File Gate UUIDs only, refuses inline bytes,
data URIs, remote bodies and public URLs, and returns `unavailable` when
scan or quarantine is not ready. Upload tokens and scan jobs stay on
File Gate. Career applications remain Slice 2 recruiting records, not
Slice 3 intake submissions (see [API gap inventory](../../docs/API_MEMBERSHIP_RECRUITING_GAP.md)).

## Closing a posting

`PostingWindow::close()` plans a transition from published to closed for the
reviewed revision. It keeps the original hiring status and deadline. The
returned revision identifies the source for a conditional write. The adapter
must check current coordinator authority, lock and reload the posting, match
the request to that posting and persist the new revision, retry receipt and
required evidence in one transaction. A missing plan refuses the change.
This module does not register a write command or grant that authority.

For a role-bound application, pass the requested `posting_uuid` in the facts
for `ResumeAccessPolicy::acceptSubmit()`. Supply a current `PostingWindow`
from authoritative storage and the current server timestamp as the second
and third arguments. Serialize this check and submission with closure.
A missing or mismatched posting, closed role, paused or filled role, or
elapsed deadline refuses submission. A missing deadline refuses submission
unless the posting is open until filled (see below). Never fall back to a general
application on lookup failure. Only trusted adapters may construct these
facts. Determine the application type before lookup and retain the requested
UUID on failure. Never pass request data directly. For a verified general
application omit the posting. Its absent reference may be omitted, null or
the exact empty string produced by casting an empty Drupal field. Whitespace
and conflicting references are refused. Existing file checks still apply.

## Record types

| Ontology row | Machine name | States |
| --- | --- | --- |
| CareerPosting | `agency_career_posting` | `draft`, `published`, `closed` |
| Application | `agency_application` | `received`, `withdrawn`, `accepted`, `declined` |

Publication validation requires `valid_through` only when `status` is
`published` and `hiring_status` is `open`. The timestamp is an exclusive
deadline. It must be later than the current request time. A paused or filled
posting may remain published with a missing or elapsed deadline.

## Open-until-filled postings

Each posting has a `deadline_required` policy. It defaults to `TRUE`, which
keeps the behavior described above. Database update
`agency_recruiting_update_11001` adds the field and sets it to `TRUE` on every
existing posting and revision, so no existing posting changes.

Set `deadline_required` to `FALSE` for a role that stays open until it is
filled:

- An open published posting validates without `valid_through`.
- Role-bound applications are accepted while the posting is published and
  `open`. Closing, pausing or filling the role stops them.
- A deadline that is present is still enforced. It must be in the future to
  publish, and applications stop at it.
- Conflicting, mismatched or missing posting references are refused under
  both policies.
- A stored deadline of `0` counts as no deadline, in validation and in
  `PostingWindow`.

Turning the policy off removes the deadline check for that role, including
for a role whose deadline has passed once `valid_through` is cleared. Treat it
as a privileged edit: the host adapter that writes postings must check the
coordinator's authority for this change, as it does for closing. Each change
is kept in the posting's revision history.

The adapter passes the stored value as the sixth `PostingWindow` argument. It
defaults to `TRUE`, so an adapter that does not pass it keeps requiring a
deadline. Treat an empty stored value as `TRUE`, as
`CareerPosting::requiresDeadline()` does. Hosts that expose the policy in an
editing form should label it plainly, for example "Open until filled".

A host adapter mapping an inclusive date-only close value should use the
start of the following calendar day in the source site's timezone as the
deadline. Calendar-day arithmetic accounts for daylight saving transitions.
Keep the original date and timezone in the projection for reverse mapping.
Use identity-preserving restore for historical records so each revision
retains its recorded publication state and deadline. Normal entity validation
applies when editing an open published posting.

An application may omit a posting reference (general, no-role application).
Both types accept explicit integer ids, UUIDs, revision ids, timestamps and
owner values, and refuse collisions. Entity access is denied by default.

This registration does not flip ontology status, write a `recruiting`
authority row or run a copier.

## Capability planning

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the complete domain
scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change this module's current storage or service ownership.

## Application intake

For a date-only deadline, use ApplicationWindow::fromLocalDate() with the
posting's original timezone. The date is inclusive. The resulting timestamp
is the start of the following local day. Preserve the source date, timezone
and deadline policy for reversal. Reject an invalid date even on a role
that accepts applications until filled.

ApplicationIntake::check() checks one file-backed submission. Supply the
requested posting UUID and reviewed revision separately from a fresh locked
posting. Only an explicit general application may omit both. The adapter
must verify the claim against the applicant and file before calling this
method. A pending scan or quarantine blocks acceptance. Never pass request
data as trusted file evidence.

The form and optional GraphQL adapter must share a submission command. These
checks do not persist an application, redeem a claim, or register a route.
Hosts must keep existing writers in place pending a qualified handoff.

## Posting terms

Run database updates before editing postings. Update 11002 adds optional
revision fields for the internal requisition identifier and public compensation
terms. Existing rows keep absent terms. A pay range needs both nonnegative
amounts, a three-letter uppercase currency code and a period. Amounts use
decimal strings with up to ten whole digits and two fractional digits.
PostingTerms checks the code format. The publishing adapter must verify
the code against the currencies supported by its site.

Use Form\PostingDeadline in an authorized editor. The radio control defaults
to Require a closing date. Open until filled explicitly permits omission.
Never infer that choice from a blank date. Applying a choice changes the
in-memory entity only. The coordinator command must validate and save the
reviewed revision and record the decision. Read applicationWindow() from
the current posting when accepting an application. A saved date remains
binding under both choices.
