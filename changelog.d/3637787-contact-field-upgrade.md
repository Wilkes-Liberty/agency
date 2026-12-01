---
section: Added
---
- Provide typed contact source fields and a PostgreSQL field-upgrade adapter
  that preserves current and historical phone values using Drupal's actual
  column mapping, with transactional rollback and writer exclusion.
- Recover rejected PostgreSQL COMMITs on the Drupal 10.6 lifecycle for contact
  upgrades and instruction dispatch, preserving failure callbacks and retry.
