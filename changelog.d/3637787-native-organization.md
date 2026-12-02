---
section: Added
---

- Add optional private workforce Organization and commercial contact storage with retained revisions, shared contact identity reservations and refusing default writers; preserve absent names and deny generic access and history deletion.

Persist private Organization commerce values under the same root UUID and revision identity, with typed lossless fields, independent root/property access, immutable retries, required transactional evidence and retained-history protection.

Keep a direct shared-identity reservation in the caller's root transaction, and move enrolled PostgreSQL sequences and MySQL counters past that number without rewinding them or committing the caller's write.

- Finish an enrolled entity save when a field asks to be written again, and accept the revision that save just reserved when a hook saves the same record.
- Scope assigned revisions to the active save of the exact entity object, so a stale clone cannot borrow another save's revision. Read live MySQL counters with unquoted table-name values.
