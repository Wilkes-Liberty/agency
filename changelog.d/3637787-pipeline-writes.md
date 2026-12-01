---
section: Added
---
- Add revision-locked pipeline transitions and actor-bound activity append with current replay authorization, required evidence, concurrent-writer exclusion and failed-commit recovery.
- Require an original activity input receipt for exact retries; preserve historical rows without inventing their request input. Reject same-stage and backward active transitions while preserving reasoned reopening.
