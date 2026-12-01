# Receipt-derived commercial record writes

`InquiryDraftRecords` implements the existing `InquiryDraftRecordsInterface`
using explicit contact/opportunity/activity storage mappings, a stored contact
claim table, immutable attribution reader, current owner eligibility and guarded
persistence callbacks. It installs no service or schema and grants no authority.

The caller must hold an intake transaction on the same connection. The persistence
port must retain current validation, revision history and required evidence, and
throw on any failure. The enclosing caller must roll back and invalidate observed
entity caches on failure; `InquiryDrafts` already supplies that boundary.

New drafts cannot update existing records or assign the configured reviewed fields.
Opportunities start inbound, references must exist, and the selected owner must
remain eligible. Provider-specific fields belong in the explicit forbidden-field
mapping. Receipt attribution requires an exact contact claim and an active contact;
first touch stays original and last touch only advances in stored receipt order.
An existing inbound receives its configured review action only while still inbound.
Both mutation reads acquire the installed row lock and refresh entity cache before
checking current state. No request payload supplies operation or draft authority.

`CommercialInquiryRecordsTest` covers actual storage, revisioned cached reads,
receipt matching, immutable attribution, current inbound state, required evidence
rollback and an independent PostgreSQL writer. The retained host adapter continues
to own current employee policy, source provenance and its private save context.
