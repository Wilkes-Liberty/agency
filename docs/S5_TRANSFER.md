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

See [S5_OPEN_QUESTIONS.md](S5_OPEN_QUESTIONS.md). Homes and proposed
contracts are decided; storage is not registered yet:

| Capability | Ontology | Registered here |
| --- | --- | --- |
| Credential | implemented S5 in `agency_credential`, claim plus append-only verification | yes |
| Availability | implemented S5 in `agency_availability`, offer plus hold | yes |
| Roster | proposed S5 participation record in `agency_roster`; no container type | no |

alpha7 already has workforce invitation and deny-by-default staff
storage. Credential and availability use their own submodules so
invitation recovery is not mixed with Slice 5 writes.

## Transfer tables

Agency is the sole authority. There is no Chronicle source, no import
point and no switch-over:

| Domain | Authority | Source today | Import | Switch-over |
| --- | --- | --- | --- | --- |
| Marketing campaigns | Agency | none | none | none |
| Expenses | Agency | none | none | none |
| Agreements | Agency | none | none | none |
| Credentials | Agency | none | none | none |
| Availability | Agency | none | none | none |
| Roster | Agency | none | none | none |

Module READMEs already carry the campaign, expense and agreement rows.
This document does not add a second authority.
