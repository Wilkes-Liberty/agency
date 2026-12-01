# Reviewing completed operating recommendations

`OperatingRunReviews` records an operator's disposition of the exact completed
recommendation they read. It permits `reviewed` and `dismissed`; neither is
commercial approval or authority to execute a recommendation.

Construct the service with an installed queue table, current clock, current
reviewer authority, a transaction-scoped review lock and required evidence.
The queue layout follows [Operating run queue](OPERATING_RUN_QUEUE.md).
The actor adapter returns a positive operator ID only after checking the
installation's current review permission and exclusion of machine/client roles.
A submitted actor ID, a cached grant or a permission inherited through mixed
roles is not an authority source.

The table is the installed authorization partition, not a request argument.
Listing and individual review access apply to that entire partition. Installations
requiring tenant or per-record review isolation must supply separately scoped
stores and lock namespaces; this class does not add multi-tenant authorization.

Every read checks current authority. The overview caps results at 100 and omits
draft text. The detail projection omits claimant and lease verifier. Last-success
reads ignore later failed or skipped runs.

A decision joins a transaction, obtains the existing review lock, locks and reads
the current queue row, and rechecks the same current reviewer after waiting.
Only a successful run with the exact result hash may be decided. The first
pending disposition is immutable. An exact retry by the original reviewer
succeeds without another evidence row; a changed disposition or actor fails.

Required evidence must persist on the same connection or use a transactional
outbox. It receives only run ID, disposition and result digest. Exceptions roll
back both records. The owned transaction scope completes before success returns,
including exact retries; an enclosing caller transaction retains final control.
No default service or host route is activated. UI, role policy and evidence
transport remain installation adapters.
