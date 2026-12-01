# Opportunity conversion

`OpportunityConversion` commits a qualified opportunity win and its contact links
in one database transaction. Construct it with the installed revisioned
opportunity and contact entity types; it installs no schema or service and
provisions no identity, seat, message or payment.

The mapped opportunity supplies `stage`, `won_client`, `sow_document`,
`sow_revision` and `contact`; contacts supply `client_user`. A fresh conversion
requires the submitted current revision at the `sow` stage. An exact retry of a
`won` record preserves its original document revision and account receipt;
changing its client or document refuses without mutation. Current operator
permission is evaluated against the freshly loaded, locked opportunity before
conversion or replay; client eligibility still applies on a retry.

The adapter supplies current authorization, current client eligibility and a
preparation callback. Preparation locks and qualifies the existing client,
verifies the signed document and its access policy, chooses the account subject,
and issues its account on the same connection. It returns a positive document
revision. The guarded persistence callback must record required evidence in that
same transaction and throw on failure. No external effect may depend on an
uncommitted conversion.

Agency locks the opportunity and linked contacts, records the win and links only
unclaimed contacts. A contact already belonging to another client refuses the
whole conversion, including earlier contact links, account issuance and evidence.
An enclosing transaction retains final commit authority. Mapped entity caches
and explicitly supplied related caches clear at root completion, including when
a caller rolls back a savepoint and later commits the root transaction.

`CommercialConversionTest` exercises commit and exact replay, current access
revocation, stale revision and stage, conflicting retry, unqualified documents,
contact conflict, evidence failure, independent writer exclusion, deferred
commit failure and caller-savepoint rollback. Eleven cases and 149 assertions pass
on both Drupal 10.6 and 11.4 with PostgreSQL 16. CI requires the portable cases
across supported lanes; the deferred-constraint case is PostgreSQL-specific.

The locked opportunity and contact reads invalidate persistent entity cache
before reloading. Authorization and linkage never reuse a cached snapshot from
before the lock, including on exact replay.
