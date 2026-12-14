---
section: Changed
---
Require Drupal 11.4 or later and PHP 8.3 or later. Drupal 10.6 and 11.3 reached
end of life on 2026-12-11, and current security advisories block installing
Drupal 10.6. CI now tests Drupal 11.4 on PHP 8.3 and Drupal 11.5 on PHP 8.4,
each with MySQL and PostgreSQL.
Migration kernel tests enable core's `text_with_summary` module where it
exists, because Drupal 11.5 moved that field type's config schema out of the
Text module.
