---
section: Fixed
---
Private CRM search excludes matches with unmapped record types or unexpected
indexed fields before pagination. Drupal.org issue #3637788.
CRM reviews and scoped listings can use a mapped stage-entry timestamp so
unrelated edits no longer reset the stalled threshold. Drupal.org issue #3637789.
