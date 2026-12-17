# Agency Availability

This optional module stores participant availability offers and
coordinator holds, and registers the `offerAvailability`,
`withdrawAvailability`, `placeHold` and `releaseHold` actions. Enabling it
creates no offers, holds, routes, forms, Views or menu links. It grants no
assignment, roster or Discovery authority.

Availability is not a commitment and a hold is not an assignment. The
ontology marks both types and the four actions as implemented.

## Record types

| Ontology row | Machine name | Stored states | Computed on read |
| --- | --- | --- | --- |
| Availability | `agency_availability` | `offered`, `withdrawn` | `unknown` after `fresh_until`, `expired` after `window_end` |
| AvailabilityHold | `agency_availability_hold` | `placed`, `released` | `expired` after `expires` |

`status` is a list field whose allowed values are the ontology states.
Only the actions change it. Computed states are never written. Neither
type is revisionable, as the ontology declares.

Entity access is denied by default, including for user 1. Access-checked
entity queries return no rows. Writes go through the actions only.

## Participant actions

`offerAvailability` and `withdrawAvailability` authorize an entitled
principal, not a Drupal permission. The host identity port
(`agency_staff.identity`) must return an active principal with an active,
exact principal binding to a person. Offers are written for that person
only. Another person's offer is `not_found`.

| Input | Rule |
| --- | --- |
| `window_start`, `window_end` | Unix seconds; start before end; the window has not ended. |
| `fresh_until` | Unix seconds; in the future and not after `window_end`. |
| `capacity` | Hours, as a positive decimal with at most four fractional digits. |
| `timezone` | An IANA identifier, such as `America/New_York`. Offsets are refused. |

Withdrawal does not release or delete holds. They read as holds against a
withdrawn offer.

## Coordinator actions

`placeHold` and `releaseHold` require an explicit
`coordinate agency availability holds` grant on a fresh, active account and a
host identity port that attests a human coordinator. User 1 does not pass
by the administrator shortcut. The package default identity port refuses.

A hold names one offer, exactly one `engagement_uuid` or
`opportunity_uuid`, a `quantity` in hours (positive, at most four
fractional digits), a reason and an expiry. The references are opaque
UUIDs; this module does not resolve them and does not depend on
engagement or opportunity storage. The reason is confidential and is not
projected or written to evidence.

Submission criterion `offer_is_current_and_not_withdrawn` refuses a hold
with `offer_not_current` when the offer is withdrawn, stale or ended. The
offer row is locked and re-read inside the transaction. A placed hold can
be released even when its offer is withdrawn or stale. Released and
expired holds are terminal.

A placed, unexpired hold reserves its quantity of the offer's capacity.
Submission criterion `hold_within_remaining_capacity` refuses a hold with
`capacity_exceeded` when its quantity is more than the capacity left after
the other placed, unexpired holds. Released and expired holds reserve
nothing. A hold stored before holds carried a quantity has none and
reserves the whole offer until it is released or expires.

## Shared action rules

Checked first: a caller-supplied `tenant` argument (`forbidden`), a passed
`not_after` deadline (`timeout`), unknown fields or a malformed
idempotency key (`invalid`). The same actor, key and payload return the
original receipt after authority is checked again. A different payload on
a reused key is `invalid`.

The record, the evidence row and the intent row commit together. If
evidence cannot be stored, nothing is written. Evidence metadata is
limited to the ontology's fields: event id, entity type, entity id,
revision id (always null; these records have no revisions), operation,
actor hash, state and effective time. The base `MinimizedOutbox` writes it,
and its `drain()` on `agency_availability.outbox` delivers rows through
Audit Chain after commit.

## Capacity read

`agency_availability.capacity` serves later consumers. It requires the
coordinator grant and returns allowlisted projections: `offer($uuid)` and
`person($personUuid)`. Each projection carries the computed offer state,
window, timezone, capacity, the hours `reserved` by placed, unexpired
holds, its holds with computed states and quantities, and conflicts:

| Conflict | Meaning |
| --- | --- |
| `holds_exceed_capacity` | Placed, unexpired holds reserve more hours than the offer's capacity. |
| `offer_withdrawn`, `offer_unknown`, `offer_expired` | Placed holds on an offer that is no longer current. |

Conflicts are surfaced only. Nothing releases or reorders a hold. Conflicts
with accepted assignments are not projected yet.

## Uninstall

The base `agency` uninstall validator refuses to uninstall this module
while it holds any record, history row, idempotency receipt or evidence
intent: "Agency recovery or evidence records must be retained". An empty
install uninstalls normally.

## Upgrade

`agency_availability_update_11001` adds the hold quantity field. Existing
holds keep their state and have no quantity, so each reserves its whole
offer until released or expired.

## Vocabularies

None. The hold reason is free text in the ontology, not a code list, so
no taxonomy vocabulary ships.

## Authority

| Domain | Authority | Source today | Import | Switch-over |
| --- | --- | --- | --- | --- |
| Availability | Agency | none | none | none |

## Capability planning

See the [capability plan](../../../../docs/CAPABILITY_PLAN.md) for the
complete domain scope and File Gate, Field Guard and Audit Chain
integration acceptance.
