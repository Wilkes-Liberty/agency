# Existing-subject conversion preparation

`ConversionPreparation` supplies the preparation and exact-replay identity ports
for `OpportunityConversion`. It never provisions an identity or profile and has
no default container authority. Construct it with the same database connection
as the conversion and account issuer; both methods require an active caller
transaction. The caller retains current operator authorization and transaction
commit/rollback, including required evidence and cache invalidation.

Mappings: `identity_type`, `profile_type`, `profile_bundle`,
`profile_owner_field`, `document_type`, `document_bundle`,
`document_published_field`, `document_kind_field`, and `document_file_field`.
Types must have SQL base storage and the document must be revisionable. The
profile owner and document file fields are entity references. The published
field is boolean; document kind must be `sow`. Existing identity-owned references
must identify both document ID and its current revision. The file uses Drupal's
file entity and must be permanent and private.

Adapters supply current identity eligibility, existing document references,
current file/identity access and account issuance with required evidence.
Preparation locks and refreshes identity, the unique existing profile, document
and file, in that order. It returns the exact signed revision after issuance.
Missing/ambiguous profiles are refused without issuance. Account issuance must
participate in the caller transaction and must not commit it. Exact conversion
replay uses `eligible()` to lock and refresh the current identity; it preserves
the already-committed conversion receipt rather than issuing again.

The host maps policy, fields and file access; it must not use a cached entity to
override current storage. A retained host regression reproduces conversion of a
withdrawn document through a warm cache before this caller swap. Portable tests
cover current identity/document reads, ownership and revision, unique profile,
private-file access, shared rollback and independent source writers.

No payment, settlement, invoice issuance or remote identity provisioning is
performed by this class. The package owner handles shared qualification; each
installation retains its explicit identity and file-policy adapters.
