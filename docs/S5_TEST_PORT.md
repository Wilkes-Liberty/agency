# Slice 5 test-port inventory

Status: **observed**. This is not a G-gate and not operator approval.

The tables below cover portable proofs for Campaign, Expense and Agreement. Existing host editorial functionality has its own integration tests.

## This change

Fail-closed proofs for unimplemented transitions on storage that already
exists in this 1.x stack:

| Proof | Surface |
| --- | --- |
| Active-campaign launch is `not_found` | `CampaignActionTest` |
| Pause and complete are not services | `CampaignActionTest` |
| Later expense states are not services | `ExpenseActionTest` |
| No agreement write service | `AgreementAccessTest` |
| Agreement stays a proposed S5 type | `OntologyContractTest` |
| No YAML action marks an expense reimbursed | `SliceFiveTransitionTest` |
| Credential and roster modules are absent | `SliceFiveTransitionTest` |
| Availability types and actions are implemented | `SliceFiveTransitionTest`, `AvailabilitySchemaTest` |
| Service YAML omits those writes | `SliceFiveTransitionTest` |
| Routing, permissions, info, install and module PHP omit those ids | `SliceFiveTransitionTest` |
| Roster has no container type; roster actions target participation | `SliceFiveTransitionTest` |
| Enabling campaign, expense, agreement and workforce does not enable those modules, types, tables or services | `SliceFiveUnregisteredRuntimeTest` |
| Uninstalling campaign, expense or agreement leaves the other domains intact and those types unregistered | `SliceFiveUnregisteredRuntimeTest` |

Credential and Roster stay unregistered. Their proposed contracts are
recorded in [S5_OPEN_QUESTIONS.md](S5_OPEN_QUESTIONS.md). Availability
is implemented in `agency_availability`; see its README.

## Cuts

No host Slice 5 class was copied. There is nothing to drop as a
duplicate.
