---
section: Changed
---
Issue #3648676: Agency Commercial Contacts now depends on Telephone 2.x (`drupal/telephone:^2.0`) instead of core Telephone and Telephone Validation. Telephone 2.x includes Telephone Validation and replaces its Composer package. Update `agency_commercial_contacts_update_10002` removes the stale `telephone_validation` module entry, only when its code is gone and Telephone 2.x is installed. It also adds Telephone 2.x's `e164` column to the contact phone field without changing stored values. Run `drush updatedb`, because update.php stops while the stale entry exists. The phone field turns off Telephone 2.x's default E.164 validation so that preserved source values still save. Hosts can call the new `TelephoneStorageUpgrade` helper for their own entities.
