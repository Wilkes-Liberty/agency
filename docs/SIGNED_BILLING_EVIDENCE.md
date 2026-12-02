# Signed billing evidence

`agency_commercial` supplies explicitly constructed `SignedBillingEvidence`.
It qualifies current won opportunity, commercial identity, unique billing
profile, account reservation, client-owned agreement revision and private bytes
on the caller's database connection. It does not grant permission, copy identity,
issue invoices, execute payment or transfer installed storage authority.

The caller must open a transaction and acquire the same subject-wide review lock
before calling `facts(profileId, opportunityId, staffFile)`. The owner locks and
reloads opportunity, identity, profile, document and file in that order. All
writers must honor the shared row/subject lock protocol. File bytes and external
policy can change independently of SQL locks: the returned digest is a current
observation which review, instruction and collection must recheck, not a durable
access grant.

## Storage mapping

Map `opportunity_type`, `identity_type`, `profile_type`, `profile_bundle`,
`profile_owner_field`, `account_field`, `registry_table`, `document_type`,
`document_bundle`, `document_published_field`, `document_kind_field`,
`document_file_field`, `tax_field` and `po_field` explicitly. The opportunity
exposes stage and won_client. Document fields default to sow_document and
sow_revision; optional opportunity_document_field and
opportunity_document_revision_field map different installed names. Native
opportunities map these to document and document_revision. Provider references
must match the configured document type and current document UUID, in addition
to the numeric ID. When won_client_uuid is present, it must match the current
identity UUID; an empty or changed value refuses qualification. Revisioned profile,
opportunity and document storage is required to preserve the digest contract.
The registry exposes profile_uuid, canonical_number and nullable retired_at.
File storage implements Drupal's FileInterface. Map the required billing fields
separately; an absent configured field is an error, not a completed checklist.

Current policy supplies enabled and policy_version. Identity eligibility stays
with the independent identity authority. The relationship adapter returns the
identity's document references as target_id and target_revision_id pairs; Agency
checks exact ownership, current revision, publication and the sow document kind.
The private-file adapter checks client reach and, when requested, staff reach.
Machine checks never impersonate the stored reviewer. Field-level staff access
remains the responsibility of the authorized host presentation adapter.

`facts()` is the stable private instruction-evidence shape, not a complete
`BillingReviews` presentation snapshot. The review adapter must separately add
`tax_present` and `po_present` from the locked profile under current field-view
permissions (or its explicitly authorized machine path). An inaccessible value
is unknown, not absent. The retained facts shape deliberately omits those flags:
automatically adding keys would invalidate exact serialized instruction snapshots
already stored by callers. Conditional fields are checked for configured
existence here; their permitted presence projection belongs at that boundary.

The result preserves the existing ordered serialized digest of policy, profile,
opportunity, document and file identifiers/revisions, file URI/metadata and
SHA-256 bytes. Changing any bound fact invalidates the prior commercial review.
The result contains private commercial facts and must not be exposed as a public
API or copied into payment-engine wire payloads.

## Qualification

Failure cases cover missing transaction or policy, changed identity/stage,
ambiguous or incomplete profile, retired/mismatched account, unowned/stale or
unpublished/wrong-kind agreement, inaccessible/temporary/public/missing file,
stale entity caches and an independent source writer. Real SQL entities and
private files are used, with current identity/file adapters supplied explicitly.

### Native-reference qualification cases

Before transferring callers, verify that an explicitly mapped native document
reference produces the same evidence as the preserved source fields. Refuse a
wrong provider type, mismatched document UUID, mismatched client UUID or stale
mapped document revision. A matching numeric ID alone must not qualify a native
provider reference. Existing source-field callers must retain their digest.
