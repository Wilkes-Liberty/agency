# Data-subject operations

The Agency Data Subject Operations module (`agency_data_subject`) answers
access and erasure requests for one person's commercial contact data in one
tenant. It provides a service and three Drush commands:

| Command | Effect |
| --- | --- |
| `agency:data-subject:locate` | Lists matching contact records and revisions. Prints IDs only. |
| `agency:data-subject:export` | Prints a JSON export of the located personal data. |
| `agency:data-subject:erase` | Plans erasure. With `--execute`, redacts current and revision rows. |

Every call writes a receipt. Enabling the module changes no records and grants
no access.

## Requirements

- `agency_commercial_contacts` and `audit_chain`.
- The restricted permission **Perform data-subject operations**
  (`perform agency data subject operations`).
- An explicit tenant UUID (`--tenant`) on every call.
- A named operator (`--operator=<uid>`): an active account with the permission.
  User 1 is refused, because it bypasses permission checks. The permission
  must be granted by a role that lists it; an administrator role alone is not
  enough.

```sh
drush agency:data-subject:locate --tenant=<tenant-uuid> \
  --email=person@example.com --reference=DSAR-1042 --operator=42
drush agency:data-subject:export --tenant=<tenant-uuid> \
  --email=person@example.com --phone='+1 202 555 0143' \
  --reference=DSAR-1042 --operator=42 > export.json
drush agency:data-subject:erase --tenant=<tenant-uuid> \
  --email=person@example.com --reference=DSAR-1042 --operator=42
drush agency:data-subject:erase --tenant=<tenant-uuid> \
  --email=person@example.com --reference=DSAR-1042 --operator=42 --execute
```

Commands print JSON. Exit status is `0` for `completed` and `none_found`, `1`
for a refusal and `2` for `partial` or `refused` outcomes (contacts under
legal hold).

`--reference` is optional. Use it for the request or ticket number. It may
contain letters, digits and `. _ : # / -`. A reference that contains an email
address or the phone number being searched for is refused.

## Matching

- **Email**: trimmed (including non-breaking spaces), NFC-normalized and
  lowercased, then compared with `email_match_key`, `email` and
  `email_original`. Stored values are normalized the same way in PHP, so
  matching does not depend on the database's case folding. Dots and plus tags
  are significant. The Gmail merge hint is not used.
- **Phone**: read with the site's phone region and compared as E.164. Stored
  values are compared through the stored E.164 column, the derived-phone
  ledger and, for rows with no E.164 value, by reading the stored text with the
  same region. A number that cannot be read is refused (`phone_invalid`).
- Both identifiers may be given. Results are the union.
- Matching runs on the current table and the revision table. A contact is
  located when any of its revisions matches.
- Contacts linked by a person merge (`merged_into_kind = person`) to a located
  contact are included and marked `matched_on: merge`.
- A contact belongs to the tenant in its current row. Other tenants' contacts
  are never read, exported or changed.

Reads run in batches of 200 rows. One request may locate at most 100
contacts; more refuses with `match_limit_exceeded`. An email search reads every
stored address in the tenant, and a phone search reads every stored phone
that has no E.164 value. Both take longer on large tenants. Revision IDs of
located contacts are held in memory, and erasure updates revision rows 200
at a time.

## Export

The export is a JSON document. It contains personal data; store and deliver
it securely.

```json
{
  "format": "agency.data_subject.export.v1",
  "generated_at": "2026-12-22T10:00:00+00:00",
  "records": [
    {
      "entity_type": "agency_commercial_contact",
      "id": 1,
      "uuid": "00000000-0000-4000-8000-000000000001",
      "matched_on": ["email"],
      "revisions": [
        {
          "revision_id": 10,
          "current": false,
          "matched": true,
          "fields": {
            "label": "...",
            "email": "...",
            "phone": {"value": "...", "e164": "..."},
            "address": {"country_code": "...", "address_line1": "..."},
            "organization_name": "...",
            "contact_restriction": "..."
          }
        }
      ],
      "derived_phone_numbers": [{"revision_id": 11, "e164": "..."}]
    }
  ],
  "receipt_id": "...",
  "tenant_uuid": "...",
  "mode": "read",
  "outcome": "completed",
  "located": [],
  "not_covered": [],
  "audit_chain": {"delivered": 1, "pending": 0}
}
```

Every revision of a located contact is exported. Besides personal fields,
each revision includes the person, client-user and merge references and the
organization name, mailbox kind, contact restriction, source and times. `matched` marks the revisions
whose values matched. Review unmatched revisions before delivery if a contact
record may have described another person in the past.

## Erasure

Erasure is a dry run unless `--execute` is given. The dry run lists the
contacts, revisions, fields and ledger rows that would be redacted, and the
contacts under hold.

With `--execute`, in one transaction:

1. Locate the contacts, lock their current rows (MySQL and PostgreSQL) and
   locate again under the locks.
2. Read legal holds. If holds cannot be read, nothing changes and the request
   is refused (`legal_hold_unavailable`).
3. For each contact without a hold, redact its current row and every revision
   row, and delete its derived-phone ledger rows.
4. Check that no personal value remains for each erased contact. If one does,
   roll back and refuse (`erasure_incomplete`).
5. Write the receipt.

After commit, entity caches and the contact cache tags are cleared.

### Redaction values

| Field | Columns | Value after erasure |
| --- | --- | --- |
| `label` | `label` | `[redacted]` (the label is required) |
| `email`, `email_original`, `email_merge_hint`, `email_match_key` | all | `NULL` |
| `phone` | all Telephone columns | `NULL` |
| `address` | all Address columns | `NULL` |
| `first_touch`, `last_touch` | all | `NULL` |
| `revision_log_message` | revision table | `NULL` |

Kept: IDs, UUIDs, revision IDs, tenant, owner and client references, person,
merge and source fields, organization name, mailbox kind and contact
restriction. Other records that reference the contact still resolve.

`contact_restriction` is kept, but the email is removed, so a
`do_not_contact` restriction can no longer match a new submission by email. A
host that must keep suppressing the address needs its own suppression list,
for example of keyed hashes.

Erasure writes directly to the contact tables. It creates no new revision and
does not run entity save hooks, so no hook can write a value back. A writer
that loaded a contact before erasure and saves it afterwards can reintroduce
values. Run erasure when contact writers are idle, then run `locate` again.

## Legal holds

The `agency_data_subject.legal_holds` service implements
`LegalHoldInterface`. The default reads
`agency_data_subject.settings:legal_holds`:

```yaml
legal_holds:
  - tenant_uuid: 00000000-0000-4000-8000-000000000001
    contact_uuid: ''        # empty: every contact in the tenant
    reference: MATTER-7     # opaque; never personal data
    expires: 0              # Unix time; 0 means no expiry
```

Held contacts are skipped and listed with their hold references. A hold on
one contact also holds every located contact merged with it, because merged
contacts describe one person. A hold reference must have the same shape as a
request reference. The outcome
is `partial` when some contacts were erased and `refused` when all were held.
A malformed entry or a failing hold service refuses the whole request. Replace
or decorate the service to consult a records-management or retention system;
it must throw when it cannot answer.

## Receipts

Each operation stores one row in `agency_data_subject_receipt`:

- receipt UUID, operation, mode (`read`, `dry_run`, `execute`) and outcome
- refusal reason, if any
- tenant UUID and operator user ID
- time
- request reference
- identifier kinds searched (`email`, `phone`), never the identifiers
- per record: entity type, ID, UUID, revision IDs, matched-on, field names,
  ledger row count, hold references and status

Receipts never contain the searched identifiers or any located, exported or
erased value. Refusals while locating, reading holds or erasing are recorded
with their reason. Unexpected storage errors are refused as
`storage_unavailable`; the underlying error is not shown, because database
errors can include query values. Input refusals write no receipt. Permission
refusals write no receipt; they are logged on the `agency_data_subject`
channel with the user ID only.

After commit, each receipt is appended to Audit Chain on the
`agency_data_subject` channel with `receipt_id`, `mode`, `outcome`,
`tenant_uuid` and `record_count`, using `logKeyed()`. When no signing key is
configured, receipts stay pending and every command reports
`audit_chain.pending`. The next command retries delivery. On SQLite, row
locks are not available, so two commands draining at once may append the same
receipt twice.

Uninstalling the module drops the receipt table. Audit Chain entries remain.
Export receipts first if your records policy requires them.

## Coverage

Version 1 covers `agency_commercial_contact` current and revision rows and the
`agency_contact_phone_derivation` ledger. The `not_covered` list in every
result names what it does not cover:

| Key | Holder | Notes |
| --- | --- | --- |
| `organization_commerce_contacts` | `agency_organization_commerce` | Business email and phone on organizations. Sole traders may be personal data. |
| `contact_source_claims` | `agency_contact_source_claim` | Source claim payloads linked to contacts. |
| `activities_and_opportunities` | `agency_activity`, `agency_opportunity` | Free-text summaries may name the person. References stay valid after erasure. |
| `people_and_staff_invitations` | `agency_person`, `agency_staff_invitation` | `contact_value` and display names. |
| `recruiting_applications` | `agency_application` | Payload, location and File Gate résumé reference. |
| `intake_and_onboarding_submissions` | `agency_intake_submission`, `agency_staff_onboard`, `agency_profile_evidence`, `agency_correction_request` | Payloads and evidence. |
| `client_user_accounts` | Drupal `user` | Portal accounts referenced by `client_user`. |
| `host_records_and_backups` | Host site, search indexes, logs, backups | Outside Agency. Follow the host's own procedures. Backups keep erased values until they expire. |

Audit Chain rows and outbox metadata written by other Agency modules hold
hashes and IDs by design and are not changed.

## Tenant context

This version takes the tenant as an explicit `--tenant` UUID. When the
installation tenant context is available, the commands will check that the
requested tenant is one the context allows. The explicit option stays
required.

## Phone normalization

Matching uses the same rule as contact phone input: the number must parse in
the site region and have a possible length. When a shared phone normalizer
service is available, matching will use it so stored and searched values are
read the same way.
