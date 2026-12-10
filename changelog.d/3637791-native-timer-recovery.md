---
section: Added
---
- Add atomic timer stop, switch and separately authorized draft recovery with explicit timezone provenance, immutable materialization pins and exact retries. Retain anomalous raw intervals without creating time.
- Preserve revocation-stopped timing separately from explicit discard; current owners can inspect their raw sessions after assignment loss while materialization still requires an accepted assignment.
- Add timer provenance fields without guessing missing historical entry pins; preserve prior UTC timer semantics during upgrade.
