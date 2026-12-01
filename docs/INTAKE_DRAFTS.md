# Automatic drafts from saved inquiry receipts

`InquiryDrafts` coordinates an internal worker's saved Webform receipt. It accepts
only a source ID or UUID, reloads stored values under a source-row lock, and
applies the host's current form declaration and intake policy before replay or
write. A draft, quarantined receipt, undeclared form or disallowed policy writes
nothing. It installs no service, route, tool or authority binding.

The caller supplies an entity map for contact, opportunity and activity, existing
receipt and claim table names, and the same email-lock namespace used by prior
writers. PostgreSQL advisory locks serialize exact email keys and conservative
merge-hint families. A stable source-UUID receipt makes retry return the original
result without creating duplicate contacts, opportunities or activities.

`InquiryDraftContextInterface` supplies current form policy, declared element
mapping, the configured eligible owner, immutable contact claims and the receipt
attribution snapshot. These ports read stored state, never request-provided
authorization facts. Claim recording must lock and re-read the candidate contact
and preserve the original submitted claim. An absent or inactive owner refuses
the worker so its existing queue can retry.

`InquiryDraftRecordsInterface` supplies guarded Entity API writes on the same
database connection. It must enforce draft-only fields and current owner policy,
validate references, and throw when required evidence cannot be written. Contact
attribution and existing inbound updates retain their guarded write paths.

Claim-only forms never link, flag or create an opportunity. Restricted contacts
cannot create an opportunity; unresolved merge hints produce `pending_reconcile`.
Activity-only policy cannot create a new contact. An eligible activity trail
reuses the existing inbound before creating another. Receipt attribution is
copied into the draft, while external-delivery and confirmed commercial linkage
remain outside this workflow.

The receipt schema adds `contact_id`, `opportunity_id` and `result_state` to the
stable `request_key`, original `input_hash` and `created` fields. The claim table
exposes `source_uuid` and its original JSON `claims`. Host mappings must preserve
the existing IDs, field contracts, tables and lock namespace during adoption.

SQL failure rolls back records, claims and receipt and clears entity caches.
Completion uses the same supported-core transaction recovery as saved inquiry
review. No result authorizes external transport; an enclosing transaction still
owns its final commit. Kernel tests use saved submissions, real entity rows,
current stored policy, SQL evidence failure and an independent competing writer.
