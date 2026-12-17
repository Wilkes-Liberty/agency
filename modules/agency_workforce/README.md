# Workforce services

This module provides invitation issuance, inspection, acceptance and recovery
services. It supplies no public route, mail delivery, login ceremony or positive
production storage adapter. Installing it does not transfer workforce authority.

An installing host must configure an agency display name and replace the
`agency_workforce.store`, `agency_workforce.provisioner`,
`agency_workforce.policy` and `agency_workforce.writer_boundary` services.
The supplied implementations refuse operations.

The storage and provisioner must use the exact database connection supplied to
the service. Issuance and acceptance own a root transaction and refuse invocation
inside another transaction. The writer boundary must check fresh storage
authority and exclude every covered issuer and consumer until root completion.
Contact and invitation locks then serialize account collision checks and token
consumption. A compatibility adapter may permit explicitly verified legacy or
shadow storage; this alone does not prove coverage of other host writers.

The provisioner creates a local account and matching profile without committing,
sending mail, logging in or making remote calls. It must freshly verify the
returned binding, contact, classification and retained language. Storage must
conditionally consume the exact record version and report one affected row.
Locked lookups must freshly read storage; acceptance verifies the digest is
absent before recording completion.
The synthetic test module demonstrates these contracts without host source.

## Internal workforce records

The module registers internal content entity types for profile evidence,
staff onboard submissions, workforce relationships and workforce
entitlements. Machine names are `agency_profile_evidence`,
`agency_staff_onboard`, `agency_workforce` and
`agency_workforce_entitlement`. They have no routes, forms, Views or menu
links. The access handler denies view, update, delete and create for every
account, including users granted the module's invitation permissions.

Entity keys accept an explicit integer id, UUID, revision id, created and
changed timestamps and owner on create. A colliding id, UUID or revision
id is refused. Profile evidence stores File Gate UUID strings only, never
file bytes or `file` entity references. Staff onboard classification is
`employee` or `contractor`; `discovery`, `client`, `partner` and
`supplier` are refused.

Invitation bearers remain on `InvitationStoreInterface`, keyed by
collection and digest. This module does not register
`agency_staff_invitation`. Existing sites that already enabled the module
gain the new types through `agency_workforce_update_10001`. Enabling the
types does not transfer workforce authority.

## Assignment readiness

`agency_workforce.readiness` (`AssignmentReadiness::readinessFor()`)
reports whether a person is ready for an assignment. It is computed on
every call and never stored, and it is not an access decision.

An assignment lists its required credential kinds in
`required_credential_kinds`, a reference to terms of the
`agency_credential_kind` taxonomy vocabulary that `agency_credential`
ships with no terms. An assignment with no requirements is ready. Each
required kind must read `verified` through `agency_credential.reads`
(`currentVerification()`). Any other state is not ready and is returned
as a reason with the kind's term id: `unknown` (no claim), `pending` (no
decision on the current evidence, including evidence replaced after a
verification), `not_yet_valid`, `rejected` or `expired`.

This module does not require `agency_credential`. Without it, a
credential requirement reads `unavailable` and is not ready; an
assignment without requirements stays ready. The result holds term ids
and states only, never issuers, scopes or evidence references.

The contract is `Drupal\agency\Readiness\AssignmentReadinessInterface`
in the base module, so `agency_engagement` evaluates it at acceptance
without depending on this module. Acceptance calls
`lockedReadinessFor()`, which computes the same answer with the
credential rows it reads locked until the acceptance transaction ends, so
a rejection that commits concurrently cannot slip through.

## Invitation digest custody

`agency_workforce_invitation` stores digest custody under the source
identity `(collection, digest)`. Absolute expiry and serialized payload
bytes are preserved; digests are never rehashed. The portable
`InvitationDigestCustody` store and `InvitationDigestCopy` helper are
available for host wiring and legacy row copy. Default ports remain
unavailable: installing the module does not replace a host key/value
adapter, flip workforce authority or enable dormant client-access
modules. Populated custody rows block routine uninstall with the other
workforce recovery tables. Existing sites receive the table through
`agency_workforce_update_10002`.

## Own-profile read

`agency_workforce.profile_reader` reads a display name by workforce Person
UUID. The optional requested subject restricts the read to that exact
authenticated subject. The service has no route and both ports refuse by
default.

- `agency_workforce.read_authority` supplies the verified issuer, subject and
  tenant and checks the current own-profile workforce entitlement. Resolve
  these from authenticated context and current policy on each call.
- `agency_workforce.profile_source` supplies an explicit workforce Person
  binding. Look up binding metadata before loading profile data. A new
  workforce Person resolves to the eligible authenticated user's reviewed
  account ID and UUID. Profile and editorial records supply projections.
  A Discovery Person is eligible only through a reviewed same-tenant link.
  Ambiguous mappings and identifier collisions refuse.

The service checks the full identity and tenant, then rechecks current
authority before and after projection. The projection adapter verifies the
binding and entitlement together at the protected read, under a consistent
storage snapshot or writer exclusion. Complete any adapter-owned transaction
before returning. Unauthorized and missing profiles and provider failures
each return only `{"outcome":"refused","reason":"not_found"}`.

Audit Chain commits a signed event before the service returns. Failed audit
appends give a generic unavailable error. Call outside a
database transaction so the receipt cannot be rolled back by the caller.
`person.profile_refused` records person and subject refusals, and
`paladin_agent.denied` records a foreign-tenant binding refusal. Each has
only `reason=not_found` as application metadata. The `person.profile_listed`
success event has empty application metadata. All three omit tenant and
identity values, profile data and request contents from application metadata.

## Invitation operation recovery

Successful operations return only after root commit. An uncertain result must
be reconciled rather than retried automatically. Acceptance recovery requires
the original bearer within its original expiry window, or an authorized
operator. Recovery is scoped to the trusted host scope and storage collection;
it never provisions on a miss. Lost issuance acknowledgement cannot recover
plaintext from a digest: an operator must revoke and reissue through host policy.

Issuance records an `invite.issued` intent. Acceptance records
`invite.claimed`, `invite.provisioned`, and `invite.consumed` in that order.
These intents commit with the business operation. Inspection and recovery do
not record lifecycle stages. Recovery receipts retain the operation names
`invitation_issued` and `invitation_accepted`. Pending evidence from earlier
versions retains its original operation names when delivered.

The internal `acceptForApplication()` method returns
`{outcome: refused, reason: not_found}` for denied acceptance. A refusal
before business work or after a confirmed rollback queues `invite.refused`
with the fixed reason `not_found`. The application receives an `unresolved`
status if refusal evidence could not be confirmed or the caller already owns
the transaction. An uncertain business commit returns its receipt ID for
reconciliation. Hosts using `accept()` retain its refusal codes and own their
refusal evidence.

Drupal cron drains at most 20 pending intents per invocation. Schedule Drupal cron and configure
Audit Chain signing before expecting delivery. An unavailable signer leaves the
intent pending for a later invocation. `InvitationJournal::drain()` also permits
a bounded host-operated drain after the business transaction. Signed append and
the delivery marker share one transaction under an outbox row lock; `logKeyed()`
alone does not provide retry protection. Stage evidence contains the event UUID, effective time
and staff classification. Refusal evidence contains the event UUID, effective
time and fixed reason. Evidence excludes bearer, onboarding URL, digest,
contact, preferred name, phone, raw identity claims, filenames and account
binding.

## Personnel evidence file qualification

The optional protected file projector takes an exact parent revision edge and
child revision binding from the host. The host authorizes both ends and verifies
that the stored file points to a unique managed-file UUID with the
expected download gate and grant class. Its read-only grant fingerprint
covers existing grant identities and expiries. No grant is created or
replayed as part of projection.

The projection holds the original file ID, display and description for each
source delta, including repeated references. It is private, request-local
data. Inverse preflight re-reads the pinned source and compares ordered values,
file identities and the host grant fingerprints. Unknown stored properties
or stale protection refuse. A caller that writes after preflight must keep
its own writer fence across qualification and the write. The projector
provides no destination or authority transition.

## Removal and retained records

Routine uninstall refuses while invitation receipts, digest custody rows or
evidence intents remain, including delivered intents. Missing or unreadable
recovery storage also refuses removal. Empty installations can be uninstalled
normally. Before retiring a used installation, stop its writers and complete an
explicit retention and recovery procedure; this module supplies no automatic
purge. An uninstall refusal is not a substitute for backup, a restore rehearsal
or a writer fence.

## Personnel grant ledger custody

`agency_personnel_grant_enrollment`, `agency_personnel_grant`,
`agency_personnel_grant_terminal` and `agency_personnel_grant_disposition`
store Agency-owned workforce grant migration control. `GrantLedger`
enrolls baselines, appends immutable coordinates, records terminal kills
and seals disposition receipts. File Gate remains the mint, redeem and
revoke authority. Host personnel grant tables, disposition providers and
writer fences stay separate until a reviewed authority switch. Enabling
the Agency tables does not transfer grant writers or enable dormant
client-access modules. Existing sites receive the tables through
`agency_workforce_update_10004`. Populated ledger rows block routine
uninstall with other workforce recovery tables.

## Signed-document mapping custody

`agency_signed_document_mapping` stores Agency-owned mapping rows with unique
envelope, open-slot and idempotency constraints. `MappingCustody` inserts
pending rows and releases an open slot after a terminal transition.
`StateMachine` can operate on this table by name. Host entity routes, forms,
provider clients and the installed `signed_document_mapping` table remain
separate until a reviewed authority switch. Enabling the Agency table does
not transfer mapping authority or enable dormant client-access modules.
Existing sites receive the table through `agency_workforce_update_10003`.
Populated mapping rows block routine uninstall with other workforce recovery
tables.

## Signed-document qualification

The internal signed-document policy consumes evidence from a trusted host
snapshot. It checks completed provider status, original envelope and account
bindings, the host PDF gate, and agreement between the fetch and scan
digests. A verified retry also compares the new evidence to the original
recorded digest, signing time, and signer count. These checks qualify
metadata agreement. Signer authenticity requires separate provider
qualification.

Attachment decisions carry the expected mapping, candidate lease and
original ordered User field pins. Same-kind replacement requires explicit
confirmation and both attach and replace permission. The proposed operation
appends after the retained pins. The host owns the authoritative database
clock, one-row compare-and-set, lease-holder fence, file and database
disposition, and required audit completion.

The read-only history check preserves mapping IDs and UUIDs, User attachment
deltas, pinned Paragraph revisions, qualified file identities and the Profile
NDA dates recorded by the source. It requires contiguous deltas in field order
and consistent protection evidence for each repeated file identity. It refuses
ambiguous signed-document links and conflicting identities. Own-subject
metadata includes only source, envelope, digest and signing time. The host
remains responsible for protected references, field permission and file
redemption.

The policy and history check are unregistered. Writer adoption requires
independent assurance of lease-holder exclusion, recoverable file
disposition, retry, and audit failure behavior.

## Signed-document state and lease storage

`SignedDocument\StateMachine` operates on an explicitly supplied installed SQL
mapping table. It owns legal state edges, expected-state compare-and-set,
database-clock expiry, exclusive attach-lease acquisition/reclaim and terminal
open-slot release. It updates exactly one row to report success. It does not
start or complete a transaction; the caller owns the enclosing evidence and
attachment transaction. `DocumentState` exposes the retained protocol values.

The mapped table must supply `id`, `state`, `expires_at`, `open_slot`,
`lease_until` and `lease_file_hash`. Supplemental transition values are limited
to `idempotency_key`, `file_sha256`, `signed_at`, `signer_count` and
`lease_file_hash`; identity, expiry and state controls cannot be overwritten by
that payload. PostgreSQL and MySQL are supported. Invalid mappings are refused
before SQL. Application timestamps never decide expiry or lease reclaim.

This is an internal storage primitive, not an authorization service. The caller
must supply current permission/subject checks, verified document evidence,
protected attachment, required audit and entity-cache invalidation. Only the
lease holder may request attaching completion or failure; this primitive does
not authenticate that holder. Live leases prevent another worker from reclaiming
or revoking a mapping. It registers no provider or public route, creates no
mapping table and transfers no installed record authority.

Real-storage qualification covers stale/illegal transitions, expiry, lease
contention from an independent connection, reclaim, rollback of terminal slot
release and protected-column denial. Retained adapters keep their existing
mapping, mutant, scan and protected-attachment integration coverage.

## Optional organization roots

[Agency Organizations](modules/agency_organization/README.md) adds private
revisioned organization storage with shared contact identity reservations and
a refusing default writer. It is separately enabled; it does not transfer CRM
history or establish business create/archive authority.

## Capability planning

See the [capability plan](../../docs/CAPABILITY_PLAN.md) for the complete domain
scope and File Gate, Field Guard and Audit Chain integration acceptance.
Future scaffold modules do not change this module's current storage or service ownership.
