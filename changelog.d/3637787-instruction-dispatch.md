---
section: Added
---
- Add an instruction-dispatch storage adapter that commits retry claims and
  required evidence before transport, rolls back failed evidence writes, and
  rejects outcomes from expired attempts after another sender has reclaimed the
  instruction. Existing source IDs and external command keys are preserved.
