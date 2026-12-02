# Native opportunity conversion

Native conversion and controlled client linkage are explicit business commands.
They register no default service, route or permission and transfer no host
authority. Installing the capability alone does not enable conversion.

## Required behavior and failure cases

- Preserve the mapped conversion journey: current operator authorization,
  selected SOW-stage revision, existing eligible client, approved identity-owned
  signed document, current private-file access and existing profile/account
  issuance. Do not create users, send mail or grant identity-provider seats.
- Keep document/file/account providers independent. Native provider references
  retain type, ID, UUID and selected document revision. Numeric IDs alone cannot
  identify provider ownership or satisfy a retry.
- A won opportunity permits only an exact client/document retry under current
  policy. A changed client, provider identity or document refuses. Stale/non-SOW
  first conversions refuse. Account issuance keeps its original request key.
- Link every ordered typed contact to the same existing client, handling person
  roots and Organization private components separately. An existing different
  client or malformed ID/UUID tuple refuses; an identical link is idempotent.
  A client association alone does not grant account access or mark an opportunity
  won. Default controlled-link policies refuse and ordinary edits stay protected.
- Client-link commands retain current root/private policy, active actor/owner,
  verified client identity, prior history and required evidence. Ordinary edits
  must also reject a replaced referenced client UUID without inventing bindings.
- The opportunity, contact revisions/components, local account issuance,
  evidence and shared identities commit in one connection/transaction. A late
  failure or outer rollback removes all new effects. Compose final verification
  after all callbacks, including prior and newly linked roots/components.
- Deny cross-connection composition, callback reentry, direct protected writes,
  current permission loss, provider/actor replacement and changed signed-document
  ownership. No input flag grants conversion or a client-binding write permit.

## Composition

Construct `ContactRecords` and `OrganizationRecords` with independent controlled
client-link policies. Their `bindClient()` commands require current revisions,
existing eligible users, original history and required evidence. Client login
activation is independent: the explicit eligibility provider may permit a
pending blocked client. Operators and record owners must remain active. Repeated links
to the same ID/UUID pair do not create revisions; a different client refuses.

`OpportunityRecords::convert()` requires the same database, entity manager,
account and tenant as its contact and Organization writers. Supply the existing
`ConversionPreparation`, an independent conversion policy and the qualified
native pipeline guard. A won retry requalifies the original client, document,
contacts and issuance without reissuing under the retry's request or actor.
Ordered duplicate contact references are preserved but linked once.

The preparation issuance adapter must return a read-only verifier after issuing
through the account owner. For `AccountNumbers`, call `issue()` and then
`verification(profileId, number)`. Supply `verification(profileId)` as the
existing-issuance adapter for retries. The verifier retains the original registry
and request bindings and refuses missing receipts instead of repairing them.

Before provider hydration or policy callbacks, preparation captures raw identity,
profile-owner population, selected document and file rows. It compares hydrated
stored predicates with current and selected history, preserves signed-file bytes,
and retains profile identity, kind and ownership while account issuance updates
its account and revision. Original document/file proofs survive issuance and
are rechecked after the last callback. All stored identity
columns are compared because eligibility and document ownership may depend on
roles or compound reference fields. Policy callbacks receive independent clones.

Installed workflows exercise mixed contacts, conflicting linkage, stale and
unauthorized conversion, late history and evidence changes, early document
approval changes, in-memory approval forgery, original issuance verification,
exact retries and complete outer rollback. These synthetic policies and fixtures
do not establish an installing host's writer fence or production cutover.

### Account custody authority

An installed account adapter may supply `operationAuthority` to `AccountNumbers`.
This callback must lock and qualify the current storage owner on the same
connection. It runs inside issuance, verification, registration and retirement
transactions, including existing-account retries that need no sequence value.
A shared allocator alone cannot fence these paths. The callback neither grants
operator permission nor activates the selected owner; those remain independent.
