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
file entity and must be permanent and private with readable signed bytes. A
file entity alone is insufficient: hashing the actual bytes must succeed.

Adapters supply current identity eligibility, existing document references,
current file/identity access and account issuance with required evidence.
Preparation first fences all SQL tables (including dedicated field and revision
tables) for the mapped identity, profile, document and file types. PostgreSQL
requires READ COMMITTED and uses transaction-scoped SHARE ROW EXCLUSIVE table
locks. MySQL requires SERIALIZABLE configured before the caller transaction;
full-range locking reads exclude new profile/field rows, and subsequent entity
reads are current locking reads. Other isolation levels are refused before
qualification. No connection isolation is changed inside the caller transaction.

This deliberately conservative, low-frequency operator boundary serializes
writes to those mapped source tables until caller completion. Keep the enclosing
transaction short; perform no remote work while holding the fence. This cost
buys predicate stability even for ordinary inserts/reassignments that do not use
a cooperative identity mutex. A future finer-grained protocol must prove the
same protection before replacing it.

Within the fence, preparation captures the selected raw identity, profile-owner
population, document and file rows before any entity hydration or policy callback.
Hydrated mapped predicates must match current and selected history. Signed-file
bytes and the captured rows are verified after callbacks. It returns the exact
signed revision after issuance.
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

Native `OpportunityRecords` composition additionally requires an issuance callback
that returns a terminal verification closure and an existing-issuance proof
adapter for retries. See [native conversion](NATIVE_CONVERSION_WRITES.md).
