# API / membership / recruiting gap inventory (DEV-991)

Status: **observed inventory for the Wilkes-Liberty extraction residual**.
This is not an authority cutover, host pin, or Drupal.org publication.

Host transport retained on every row: generic CMS GraphQL, OIDC session
plumbing and Keycloak as IdP. Agency owns business policy and allowlisted
projections only where a storage-free owner already ships.

## Career application S2 / S3 boundary

**Resolved 2026-10-22** (not operator-open). Recorded in
[Workforce transfer](WORKFORCE_TRANSFER.md) §12 item 4 / S2-L5 and
[CRM transfer](CRM_TRANSFER.md) §10.6:

- Career postings and the résumé/application workflow move to Agency in
  Slice 2 under `agency_recruiting`.
- `career_application` copies onto `agency_application`, not
  `agency_intake_submission`.
- Host keeps public rendering transport and the `/careers/apply` form door.
- File Gate, Field Guard and Audit Chain carry over. Close-date extension
  remains a Slice 2 G1 item, not a Slice 3 reopening.

Do not invent a different split. Do not reopen.

## Observed Agency owners (this package)

| Host surface | Agency owner | Notes |
| --- | --- | --- |
| `chronicle_api` commercial-account scalars | `CommercialAccountProjection` | Host adapter wraps Agency allowlist. |
| `chronicle_api` clientProfile feed composition | `ClientProfileProjection` | Composes company/tier/manager + commercial scalars; not person own-profile. |
| `chronicle_api` client deliverables / invoices listing | `ClientDocumentListing` | Metadata only; pay rails absent. |
| `chronicle_api` payment-read / collection decision | `PaymentReadPolicy`, `PaymentCollectionPolicy` | Storage-free ownership + billing evidence facts. Moneta execution stays separate. |
| `chronicle_api` instruction-source capability | `InstructionSourcePolicy` | Dedicated consumer only. |
| `chronicle_client_auth` membership / eligibility | `ClientMembershipPolicy` | Policy only; OIDC ceremony stays host. |
| `career` / `career_application` storage | `agency_career_posting`, `agency_application` | Deny-by-default; no routes or copiers. |
| Résumé claim-scoped access / submit UUID gate | `ResumeAccessPolicy` | File Gate UUID only; scan/quarantine stay File Gate. |
| Person own-profile / account-summary reads | `WorkforceProfileReader` and related ports | Host GraphQL doors remain host-stay in [TEST_PORT](TEST_PORT.md). |

## Host-retained (explicit non-move)

| Surface | Reason |
| --- | --- |
| Generic CMS GraphQL server, schema compose, CSRF, cache headers | Transport. |
| OIDC / Keycloak IdP, authmap providers, visitor redirect | Shared identity. |
| Career public list/detail rendering, apply form door | Host editorial and form mechanics. |
| `CareerResumeUploadService` quarantine / scan job store | File Gate carry-over. |
| Moneta / payment-engine execution, PaymentIntent, settlement | Engine ownership unchanged. |
| `chronicle_crm` write paths | Owned by the CRM residual worker; not this slice. |

## Remaining gaps (not closed by this inventory)

1. Host `ClientProfile` GraphQL producer still builds the allowlist locally
   until a reviewed Agency pin switches it to `ClientProfileProjection`
   (same pattern as commercial-account scalars after agency#95).
2. Host adapters still evaluate payment-read against local services until a
   reviewed Agency pin switches `chronicle_api` / `wl_api` wrappers (same
   pattern as commercial-account scalars after agency#95).
3. Commercial-feed audiences and cutover timing remain open operator
   decisions in [Time transfer](TIME_TRANSFER.md) §10 items 2 and 5 —
   do not invent.
4. Client-membership durable representation (object vs policy-only) remains
   open in Time transfer §10 item 3; policy already ships.
5. Recruiting `submitApplication` command service, posting publish/close
   actions and ID-preserving copiers remain expand work after G1 items.
6. PersonProfile / accountExists GraphQL residual authz stay host-cut in
   TEST_PORT; Agency owns workforce read ports, not those GraphQL doors.

## Payment execution wall

`PaymentReadPolicy` and `PaymentCollectionPolicy` return only
`allow` / `deny` / `unavailable`. They do not call
`Payment\MonetaResponse`, create obligations, prepare PaymentIntents or
allocate receipts. Statement and time acceptance already refuse the
payment-engine action token (`AgencyStatementPaymentBoundaryTest`).
Client-profile and commercial-account feeds never call a payment engine.
Moneta execution stays separate.
