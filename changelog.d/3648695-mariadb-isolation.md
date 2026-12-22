---
section: Fixed
---
Commercial conversion preparation failed on MariaDB before 11.1, which names
the isolation variable `tx_isolation`. It now reads the right variable.
Drupal.org issue #3648695.
