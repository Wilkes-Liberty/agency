# Synthetic Organization commerce history

The adjacent JSON captures the two Organization-shaped revisions produced by
an installed contact-source preflight fixture. All records, account UUIDs,
labels, addresses and mailboxes are synthetic. The fixture retains the original
private value tree; it does not describe an operational tenant or account.

The installed storage test binds these values to its own synthetic native root
revisions. It checks SQL round trips, access refusals, immutable retry and outer
rollback. That proves component storage, not a completed source migration.
