---
section: Fixed
---
Commercial conversion preparation failed on MariaDB before 11.1, which names
the isolation variable `tx_isolation`. It now reads the right variable. CI
runs the full functional matrix on MariaDB 10.11 with Drupal 11.4, and the
README states the supported database engines. Drupal.org issue #3648695.
