# API / membership / recruiting gap inventory (DEV-991)

Status: **observed inventory for the Wilkes-Liberty extraction residual**.
This is not an authority cutover, host pin, or Drupal.org publication.

Host transport retained on every row: generic CMS GraphQL, OIDC session
plumbing and Keycloak as IdP. Agency owns business policy and allowlisted
projections only where a storage-free owner already ships.

## Career application S2 / S3 boundary

**Resolved 2026-10-22** (not operator-open). Recorded in
[Workforce transfer](WORKFORCE_TRANSFER.md) §12 item 4 / S2-L5 and
[CRM transfer](CRM_TRANSFER.md) §10.6. Do not reopen.

## Observed Agency owners (this package)

| Host surface | Agency owner | Notes |
| --- | --- | --- |
| `chronicle_api` commercial-account scalars | `CommercialAccountProjection` | Host adapter wraps Agency allowlist. |
| `chronicle_api` clientProfile feed composition | `ClientProfileProjection` | Composes company/tier/manager + commercial scalars; not person own-profile. |
| `chronicle_api` client deliverables / invoices listing | `ClientDocumentListing` | Metadata only; pay rails absent. |
| `chronicle_api` instruction-source capability | `InstructionSourcePolicy` | Dedicated consumer only. |
| `chronicle_client_auth` membership / eligibility | `ClientMembershipPolicy` | Policy only; OIDC ceremony stays host. |
| Person own-profile / account-summary reads | `WorkforceProfileReader` and related ports | Host GraphQL doors remain host-stay in [TEST_PORT](TEST_PORT.md). |

Payment-read / collection policies and résumé access qualification are
tracked on the parallel DEV-991 API branch (agency payment-read PR) and
are not reinvented here.

## Remaining gaps

1. Host `ClientProfile` GraphQL producer still builds the allowlist locally
   until a reviewed Agency pin switches it to `ClientProfileProjection`
   (same pattern as commercial-account scalars after agency#95).
2. Payment-read host adapter still uses local `PaymentReadAuthority` until
   the Agency payment-read policy lands and is pinned.
3. Commercial-feed audiences / cutover timing remain open in
   [Time transfer](TIME_TRANSFER.md) §10 items 2 and 5 — do not invent.
4. Recruiting submit/publish actions and copiers remain expand after G1.

## Payment execution wall

Client-profile and commercial-account feeds never call a payment engine,
create obligations or allocate receipts. Moneta execution stays separate.
