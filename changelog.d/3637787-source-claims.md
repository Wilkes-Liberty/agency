### Added

- Preserve reviewed contact source claims in private migration custody, including
  pending claims, exact payload text and source keys distinct under database
  collation. Require current tenant/root bindings and a qualified copy transaction;
  reject conflicting retries and callback drift, retain evidence atomically, and
  block routine removal while claims remain. Installed-storage verification now
  reconstructs the complete contact source envelope from native roots, commerce
  history and retained claims. Full host copying and authority qualification remain
  separate ([#3637787](https://www.drupal.org/project/agency/issues/3637787)).
