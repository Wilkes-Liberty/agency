---
section: Fixed
---

Keep a direct shared-identity reservation in the caller's root transaction, and move enrolled PostgreSQL sequences and MySQL counters past that number without rewinding them or committing the caller's write.

- Finish an enrolled entity save when a field asks to be written again, and accept the revision that save just reserved when a hook saves the same record.
