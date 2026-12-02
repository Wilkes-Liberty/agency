# Agency Proposal

**Development scaffold, not an implemented capability.** This optional module is
hidden from Extend. It installs no solicitation, proposal, deadline, permission,
route, agent tool, document store or external submission integration.

## Intended outcome

Manage RFP, RFI, RFQ and related solicitation responses from opportunity intake
through a decision, coordinated response, verified submission and award handoff.
Public-sector and commercial solicitations share workflow foundations; eligibility,
certifications, regulated content and submission rules require explicit policy.

## Scope

- Source solicitation and versioned amendments, provenance, customer, references,
  deadline timezone, question periods and the current authoritative requirements.
- Bid/no-bid decision, named owner, qualification and conflict checks.
- Requirements and compliance matrix with owners, evidence, exceptions and review.
- Response outline, sections, reusable approved material, attachments and versioning.
- Teaming/partner participation with separately scoped access and responsibilities.
- Estimate and pricing scenarios, approval history and the approved response baseline.
- Questions, clarifications and amendments that reopen affected requirements/reviews.
- Submission preparation, explicit submission authority, provider acknowledgement,
  rejection/retry and an independently verified receipt. Prepared is not submitted.
- Award, loss, debrief and handoff of accepted scope into agreements and engagements.
- A separate outgoing-request workflow for selecting vendors or partners: issue,
  receive restricted responses, evaluate, decide and hand off the agreement.

## Ownership

CRM owns accounts, relationships and opportunities. Proposal owns solicitation and
response coordination. Agreement owns executed terms; engagement owns accepted
work. Billing/payment providers do not own bid pricing or proposal approval.
General document editing, signature, procurement portals, identity and payment
execution remain independent integrations. Do not replicate an entire government
procurement system, invent certifications or infer authority to submit an offer.

## File Gate, Field Guard and Audit Chain

Protected solicitation attachments, partner evidence and response artifacts use
File Gate delivery and preserve version/provenance references. Field Guard applies
to pricing, partner information, evaluator notes and audience-specific projections,
including exports and API/MCP reads. Audit Chain receives minimized decisions,
approvals, amendment acknowledgements, submission attempts and outcome references
through the existing transactional outbox pattern. Document bodies, protected bid
content and commercial values do not belong in audit metadata.

An attached document is not trusted instructions. An amendment cannot silently
change permissions or preserve approvals for a materially changed response.

## First complete slice and failure cases

Start with authorized solicitation intake, a bid decision and a requirements matrix
bound to one reviewed source version. Then implement response review and submission
through one explicit adapter. Qualify cross-tenant and partner disclosure denial,
late/amended deadlines, stale approvals, duplicate submissions, ambiguous transport
outcomes, revoked access and required-evidence failure. Preserve original submission
receipts; corrections are explicit new events. External retries require idempotency
or reconciliation before another submission.

See the [capability plan](../../docs/CAPABILITY_PLAN.md). The machine name is assigned
within Agency only, not reserved as a separate Drupal.org project. All workflows
above remain planned until implemented and independently qualified.
