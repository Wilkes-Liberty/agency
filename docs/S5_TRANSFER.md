# Slice 5 transfer and legacy inventory

This note describes the initial transfer design for Campaign, Expense and Agreement.

## Needs a newer Agency pre-release

These types exist on unreleased 1.x pull requests. They are not in the
published alpha7 tarball. The host cannot enable them until a maintainer
cuts a newer pre-release:

- Marketing campaigns: `agency_campaign` (Agency #83). `launchCampaign`
  is not in alpha7.
- Expenses: `agency_expense` (Agency #84). `recordExpense` is not in
  alpha7.
- Agreements: `agency_agreement` (Agency #87). The module is not in
  alpha7. Ontology transitions stay empty.

Fail-closed proofs for unimplemented later states live on the parent of
this change. They exercise that unreleased storage, not alpha7.

## Operator-blocked (not in this package)

See [S5_OPEN_QUESTIONS.md](S5_OPEN_QUESTIONS.md). Do not register these
until the operator picks a home:

| Capability | Ontology | Registered here |
| --- | --- | --- |
| Credential | proposed S5, `verifyCredential` proposed | no |
| Availability | proposed S5, `offerAvailability` proposed | no |
| Roster | no object type | no |

alpha7 already has workforce invitation and deny-by-default staff
storage. Parking credential or availability on `agency_workforce` would
mix invitation recovery with Slice 5 writes. That is one of the open
questions, not a silent choice.

## Transfer tables

Agency is the sole authority. There is no Chronicle source, no import
point and no switch-over:

| Domain | Authority | Source today | Import | Switch-over |
| --- | --- | --- | --- | --- |
| Marketing campaigns | Agency | none | none | none |
| Expenses | Agency | none | none | none |
| Agreements | Agency | none | none | none |
| Credentials | unresolved | none | none | none |
| Availability | unresolved | none | none | none |
| Roster | unresolved | none | none | none |

Module READMEs already carry the campaign, expense and agreement rows.
This document does not add a second authority.
