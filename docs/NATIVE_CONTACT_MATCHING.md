# Native contact matching

Failure cases: exact matches must include both person contacts and current private
Organization commerce; a foreign tenant, merged root, stale commerce revision,
ambiguous identity or hint-only mailbox must never select a contact. Current
restrictions must survive cached entity state. Denied or changing installation
policy must refuse, and callback changes must roll back with the reader.

`NativeContactLookup` is an explicitly composed internal policy reader. Its trusted
installation supplies the tenant UUID and current authority assertion. It registers
no service, route, generic entity access or transport permission. It returns private
policy inputs, not permission to expose contact records. Callers must separately
apply their current actor and field grants before showing any data.

The reader uses current locking SQL reads across person contacts and the exact
Organization UUID/revision commerce pair. Exact duplicates remain ambiguous;
Gmail dotless hints never select an identity. Shared numeric-ID collisions refuse.
The reader refuses more than 100 matching rows in either population rather than
silently truncating ambiguity. It rechecks policy and the selected set before
returning and retains any enclosing transaction. This read is not an email-key
reservation; a writer must supply its own exclusion and retry discipline.

`contact_allowed` requires exactly one match, no hints, explicit contact permission
and a person mailbox. A role mailbox is not an Organization discriminator. Existing
opportunity and marketing restriction flags preserve their separate policy contract;
consumers must not interpret them as consent to send a message.

This composition requires complete private commerce for every Organization in
its tenant population. A root without its exact current commerce row refuses the
entire lookup, including absent-email decisions. It cannot guess that missing
custody means a noncommercial Organization. An installation with mixed or partial
Organization ownership must keep this provider unavailable until it supplies a
qualified population boundary. No values are reconstructed from an older row.

Current row locks use `NOWAIT` on PostgreSQL and MySQL. Busy rows refuse immediately
rather than waiting while holding the authority lock in reverse order to a writer.
Callers may retry the refusal; they must never convert it to an absent match.
