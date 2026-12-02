---
section: Added
---
Extract immutable source-event contact claims and bounded private reads, preserving first claims across retries and caller rollback while refusing changed contact selection and revoked readers.
- Refuse claim creation when a locking read observes a newer contact revision than the transaction snapshot, including concurrent restriction changes on MySQL.
