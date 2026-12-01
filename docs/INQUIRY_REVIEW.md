# Saved inquiry review and opportunity receipts

`agency_commercial` provides three injectable adapters for a host's existing
inquiry workflow. They install no routes, services, entity types or authority
binding. Webform is required only when the host uses saved inquiry review.

- `InquirySource` reloads the active account and saved Webform submission on
  every read. The host supplies reviewer permission and declared-form policy.
  Drafts and inaccessible sources refuse. One inspection supplies both the approved delivery reference and the token.
  Tokens hash ordered stored element rows, source UUID and that reference; unsaved
  object values cannot change the inspected source.
- `OpportunityRequests` serializes arrivals using a PostgreSQL transaction
  advisory lock, writes a bounded opportunity through the host Entity API port,
  and stores the original input fingerprint and resulting record ID. Replay
  reloads the record and rechecks current access. Changed input cannot reuse a
  key, and agent input cannot supply external linkage.
- `ReviewedInquiry` locks the saved source row, repeats authorization and token
  validation, adds server-owned linkage and calls the opportunity writer. The
  source UUID determines a shared receipt key across reviewers. Required review
  evidence belongs to the same transaction as the opportunity and receipt.

The host retains form declarations, permission identifiers, entity/table names,
the delivery-store adapter and required audit event formatting. Writer ports
must enforce current create/update authority and write their required evidence
on the supplied connection. Evidence ports must throw on failure; a successful
return means their durable write succeeded, not merely that an event was queued
elsewhere. Record-reset ports clear entity caches after rollback.

Delivery observation is read-only. A missing, pending or malformed reference
refuses review and requires reconciliation; these adapters never repeat an
external POST. They do not perform payment, notification or delivery transport.

The receipt table contract is `request_key` (64-character primary/unique key),
`input_hash` (64 characters), `opportunity_id` (integer) and `created` (integer).
The host supplies the same existing table and lock prefix when adopting the
adapter so old receipts and concurrent callers retain their identity.

Write adapters require PostgreSQL. Every supported core completes the owned
transaction scope before returning. On cores before 11.3, the public transaction
completion lifecycle is invoked while retaining the wrapper for failed-COMMIT
recovery; newer cores use `commitOrRelease()`. Deferred COMMIT failure preserves
the original error, rolls back entity/receipt writes and recovers connection
state for retry. An enclosing transaction still owns its final commit; these
adapters do not authorize external execution from an uncommitted result.

Kernel tests use saved Webforms, actual users/permissions, Entity API writes,
SQL evidence constraints and an independent database connection. They cover
revoked or blocked access, changed stored values, unknown delivery, server-owned
linkage, original-input replay, audit rollback, writer exclusion and failed
COMMIT recovery. The source-reader cases run on every supported database lane;
PostgreSQL lanes additionally require the transactional write cases.
