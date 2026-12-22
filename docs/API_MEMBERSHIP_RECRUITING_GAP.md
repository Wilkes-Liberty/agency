# API, membership and recruiting integration

Agency supplies business rules and read projections. The host supplies its
GraphQL transport, caching, CSRF protection, sign-in and rendering. Each
adapter must check the caller's authority before returning projected fields.

## Read services

| Surface | Agency service | Host responsibility |
| --- | --- | --- |
| Commercial account | `CommercialAccountProjection` | Expose the permitted account fields. |
| Client profile | `ClientProfileProjection` | Compose the company, tier, manager and commercial fields for the authorized client. |
| Deliverables and invoices | `ClientDocumentListing` | Expose permitted document metadata. |
| Payment reads and collection | `PaymentReadPolicy`, `PaymentCollectionPolicy` | Supply billing evidence and enforce the decision. |
| Instruction sources | `InstructionSourcePolicy` | Restrict the projection to its designated consumer. |
| Client eligibility | `ClientMembershipPolicy` | Complete the sign-in and redirect flow. |
| Workforce profile | `WorkforceProfileReader` and related ports | Authorize the caller and render the profile or account summary. |

Commercial feed audiences, cutover and durable membership representation are
covered in [Time transfer](TIME_TRANSFER.md). The [test inventory](TEST_PORT.md)
describes authorization checks that belong to the host.

## Recruiting records and files

The recruiting module provides `agency_career_posting` and `agency_application`
storage. Map a career application to `agency_application`. The
`agency_intake_submission` type serves business intake. See
[Workforce transfer](WORKFORCE_TRANSFER.md) and [CRM transfer](CRM_TRANSFER.md).

Hosts own the public listing, detail page and site URLs. The target is a
reusable Agency application form and submission command, with an optional
GraphQL adapter applying the same rules. Existing host forms remain active
until their records, file claims, review workflow and rollback are qualified.
The module
grants no recruiting authority at installation. See the
[recruiting module](../modules/agency_recruiting/README.md) for current
access defaults, posting deadlines and revision-preserving imports.
`ResumeAccessPolicy` checks access to a File Gate UUID. File Gate retains
responsibility for quarantine and scanning.

## Payment execution

`PaymentReadPolicy` and `PaymentCollectionPolicy` return `allow`, `deny`
or `unavailable`. Creating obligations, preparing payment intents and
allocating receipts belong to the payment engine. Client profile and
commercial account projections perform reads only.
