# Agency 1.0.0-alpha20 — release preparation

This candidate adds optional private Organization and commercial-contact stores,
shared identity fixes and the primitives for preserving reviewed contact history.
It follows alpha19 preparation `8e5e6bdf2067dd15c0f2fc2a52fc163d327bb641`.
The qualified runtime is `a0e9fc8e61608cd14b1cc4b48b17950d51b9cbdd`, merged
in `feca53c24a7a5d3a69b99f895d54694f7f915ff8`.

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
  mutations. It does not substitute cached source values for current storage.
- Structural mapping fits the existing migration history manifest and lineage
  store. Revision digests cover original source-shaped history; retained mapping
  excludes private business field values. Reconstruction preserves reviewed
  revision order, including nonascending source order, after JSON persistence.
- Source-claim custody preserves pending and bound claims, exact opaque keys,
  payload bytes, timestamps and order. Hash-based identity avoids accidental
  collapse under database collation. Bound claims pin the native root and tenant;
  immutable retries and evidence rollback are enforced. Retained claims prevent
  routine removal of their owner.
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
revision order. PHPCS and whole-package static analysis pass. All six required Drupal/database source lanes passed at that runtime. Independent
findings review caught the revision-order defect, which was reproduced, fixed
and re-reviewed. The final preparation must complete its checks before tagging;
the downloaded release candidate must match the verified source.

These are synthetic storage qualifications. The default restoration, projection,
commerce and claim guards refuse. No production writer fence, complete host
population copier, source authority transfer or public contact API is established
by installing these modules. Full source/account/claim reconciliation, native
business commands, remaining caller adoption and operational qualification are
still separate work. An experimental scaffold is not an implemented feature.
Payment execution remains behind an independent engine contract.
