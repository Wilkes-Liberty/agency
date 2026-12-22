# Relationship profile visibility proposal

[Issue #3637786](https://www.drupal.org/project/agency/issues/3637786) needs
policy and interface review before any new audience can receive data.
This proposal adds no fields, routes or grants.

## Existing contracts

[ProfileAudience](../modules/agency_staff/src/Workforce/ProfileAudience.php)
accepts only `own` and `account_summary`. Preserve their fields, errors and
write restrictions. The summary stays read-only. The separate
[workforce reader](../modules/agency_workforce/src/Read/WorkforceProfileReader.php)
returns only the entitled person's display name. Keep its generic refusal
and required audit receipt. None of these paths accepts an audience override.

## Proposed field review

The self column describes a proposed editor for an authorized person.
**Edit** means the person supplies the value. **Review** means the person
can request correction from the source owner. **Share** requires a separate
opt-in for that field, audience and scope. **Omit** excludes the key and value.

| Field | Self | Same organization | Engagement team | Approved network |
| --- | --- | --- | --- | --- |
| Display name | Review | Share | Share | Share |
| Professional introduction | Edit | Share | Share | Share |
| Organizational responsibility | Review | Share | Omit | Omit |
| Self-described expertise | Edit | Share | Share | Share |
| Service interests | Edit | Omit | Omit | Share |
| Timezone | Edit | Share | Share | Omit |
| Working preferences | Edit | Omit | Share | Omit |
| Named contact designation | Review | Share | Share | Omit |
| Current shared task label | Review | Omit | Share | Omit |

A designation describes the subject's role only. Exclude other people's
names and contact details. A task label requires separate permission for
both people to read the same task. Use the authoritative account, membership,
contact and assignment records for reviewed fields. Keep source and revision
references available to the correction owner only. Render authored text as
plain text and require review for private details before sharing changed text.

Exclude customer names, relationship lists, staffing, work history, identity
documents, tax records, agreements, pay, banking, private reviews and file
references from every column. Document delivery requires separate authorization.

## Proposed access and interface contract

1. Agency resolves the authenticated viewer, tenant and unique person binding
   before lookup. A login, roster entry or Discovery invitation alone grants
   no profile access. Worker, client and partner relationships remain distinct.
2. Require current membership for both colleagues in the same organization
   and permission to read colleague profiles. For a team, require current
   assignments for both people on the same engagement and team profile access.
   For the network, require explicit approval for both people in the same
   network. Evaluate one scope per request. Never union the columns.
3. Intersect that column with current sharing choices, field markings and
   field permissions. Recheck before returning. Omit unapproved properties
   from the response, page and search results. Use private, no-store responses.
   For missing or unauthorized profiles return the same generic refusal.
4. The editor requests a preview for one eligible scope. Agency computes the
   projection using the same rules as a read. Show only the fields eligible
   for that scope and explain that a viewer's permissions may narrow it.
   Preview cannot publish, enumerate viewers or change membership.
5. Save edits and sharing choices against the reviewed revision. Reject
   stale changes and require a fresh preview. Revocation or departure ends
   affected sharing immediately, including outstanding previews. Rejoining
   requires fresh consent. Sharing never creates a role, assignment or grant.
6. Record profile, membership and sharing changes with actor and scope
   references, action, revision and a deduplication key. Exclude field values
   and credentials. Require durable local evidence before publication.
   If evidence delivery fails, keep withdrawn access closed and retry delivery.

| State visible to authorized owner | Next action | Responsible party |
| --- | --- | --- |
| Empty | Complete the profile and preview selected fields | Profile owner |
| Pending verification | Check the source record and decide the correction | Source owner |
| Unavailable | Restore the provider and retry without cached data | Service operator |
| Revoked | Review current eligibility before a new sharing request | Relationship administrator |

## Acceptance before exposure

Agree on request scope, result fields, errors, revision checks and translated
state messages with the interface team. Use two synthetic organizations, two
engagements and an approved network. Give each field a distinct test value.
Compare every column in the service response, owner preview and rendered page
with sharing off and on. Check a viewer with narrower field permissions.
Verify that an unrelated client, former member, unrelated roster participant
and anonymous visitor cannot distinguish a private profile from a missing one.

Repeat during correction, stale save, consent withdrawal, departure, rejoin
and provider failure. Verify evidence rollback and retry without duplicate
events. Confirm existing own-profile and summary responses remain unchanged.
