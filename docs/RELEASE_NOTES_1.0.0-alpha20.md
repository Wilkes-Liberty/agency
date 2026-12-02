# Agency 1.0.0-alpha20 — release preparation

This candidate adds optional private Organization and commercial-contact stores,
shared identity fixes and the primitives for preserving reviewed contact history.
It follows alpha19 preparation `8e5e6bdf2067dd15c0f2fc2a52fc163d327bb641`.
The runtime candidate is `02e3c71c8165a12033919835b97d03c6d3d07f30`, including
the contact lineage baseline `feca53c24a7a5d3a69b99f895d54694f7f915ff8`.

## Included behavior

- Optional Organization and person-shaped commercial-contact roots retain exact
  source identities, revisions, absent names and reviewed identity bindings.
  Organization commerce values remain a separately authorized private component
  under the same root UUID and original revision ID.
- Explicitly enrolled writers share source/target ID and revision reservations.
  Reservations remain in the caller's transaction. Re-entrant entity saves and
  repeat field writes finish using the exact entity object's reserved revision;
  stale clones cannot borrow another active save's reservation.
- A private restoration helper writes reviewed root history through the installed
  Drupal table mapping, preserving IDs, UUIDs, values and current selection.
  Conflicting rows, changed retries and callback mutations refuse. Required
  evidence and the caller's outer transaction govern the write.
- Private reconstruction reads actual native rows and commerce values. It
  detects missing history, identity/tenant drift and authorization callback
  mutations. Current base fields must agree with the selected revision before
  reconstruction. It does not substitute cached source values for current storage.
- Structural mapping fits the existing migration history manifest and lineage
  store. Revision digests cover original source-shaped history; retained mapping
  excludes private business field values. Reconstruction preserves reviewed
  revision order, including nonascending source order, after JSON persistence.
- Source-claim custody preserves pending and bound claims, exact opaque keys,
  payload bytes, timestamps and order. Hash-based identity avoids accidental
  collapse under database collation. Bound claims pin the native root and tenant;
  immutable retries and evidence rollback are enforced. Retained claims prevent
  routine removal of their owner.
- Migration callbacks retain exact transaction scopes before subsequent
  writes. Discovery and inventory callbacks have owned boundaries; retained
  savepoints unwind on refusal. Losing the caller's transaction prevents new
  failure receipts. These checks cannot undo independent commits made by a
  violating callback; qualified adapters must never commit or perform transport.
- Thirteen hidden experimental scaffolds document API, MCP, CRM, billing, time,
  personnel, credential, availability, roster, portal, proposal/RFP, JSON:API and
  GraphQL scope. They register no routes, tools, domain schemas or permissions.
  Existing invoice and time ownership is unchanged.

Canonical behavior records are [commercial extraction](https://www.drupal.org/project/agency/issues/3637787)
and [capability scaffolds](https://www.drupal.org/project/agency/issues/3643448).
See [CRM transfer](CRM_TRANSFER.md), the
[commercial-contact documentation](../modules/agency_commercial/modules/agency_commercial_contacts/README.md)
and [changelog](../CHANGELOG.md).

## Qualification and limits

Focused source-claim custody checks pass three tests and 81 assertions on Drupal
10.6/PostgreSQL, Drupal 11.4/PostgreSQL and Drupal 11.4/MySQL. The combined native
root, commerce, claim and stored-mapping scenario passes one test and 189
assertions on each of those lanes. It exercises actual stored reconstruction,
changed-value refusal, default-guard refusal, scope mismatch and reversed
revision order. Ten focused migration batch and resume cases pass on those
same three database/core lanes, including transaction loss, scope replacement,
retained descendants and inventory cleanup. PHPCS and whole-package static
analysis pass. Independent findings review caught revision-order and inventory
callback defects, which were fixed and re-reviewed. The runtime and final
preparation must complete all six required Drupal/database lanes before tagging;
the downloaded release candidate must match the verified source.

These are synthetic storage qualifications. The default restoration, projection,
commerce and claim guards refuse. No production writer fence, complete host
population copier, source authority transfer or public contact API is established
by installing these modules. Full source/account/claim reconciliation, native
business commands, remaining caller adoption and operational qualification are
still separate work. An experimental scaffold is not an implemented feature.
Payment execution remains behind an independent engine contract.
