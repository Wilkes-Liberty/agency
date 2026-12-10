---
section: Added
---
- Add native private-time copy, split, move and compensating undo with revisioned edit history, current assignment checks and atomic evidence rollback. Install empty edit storage without adopting pre-existing tables; retain populated history during uninstall.
- Acquire installation authority before the native writer mutex, preserving a consistent lock order through command and read transactions.
