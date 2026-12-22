# Update-path fixture

`telephone-1-contacts.php.gz` is a database of a synthetic site that has not
yet run the Telephone 2 updates. `TelephoneOneUpgradePathTest` loads it and
runs every pending update through update.php.

The fixture holds:

- the minimal profile with Agency Commercial Contacts and its dependencies,
  and every core database driver module, so it loads on each driver;
- the contact phone in the Telephone 1 layout: one shared `phone` column in
  the base and revision tables;
- `telephone_validation` in `core.extension` with no code, its schema version,
  `telephone_validation.settings` (format 1, countries US and CA), and a
  telephone field on users that carries the same settings as third-party
  settings;
- Telephone 2 post-updates, Agency Commercial Contacts updates from 10002,
  Agency Commercial update 10006 and the retirement post-update all pending;
- five synthetic contacts: a readable phone with an older revision, an
  unreadable phone, an empty phone, a phone with surrounding whitespace and a
  NULL phone.

All values are synthetic.

## Regenerating

Use a disposable Drupal codebase with Agency, Address and Telephone 2 installed
with Composer, the same way CI builds its host, and an empty MySQL or MariaDB
database. From the web root:

```
php modules/contrib/agency/tests/fixtures/update/generate-telephone-1-contacts.php \
  mysql://user:password@host/database
```

The script installs the site, which writes `sites/default/settings.php`, so it
refuses to run when that file exists. It then rewinds the site to the state
described above and dumps it with core's `dump-database-d8-mysql` command into
`telephone-1-contacts.php.gz`. Delete the generated `sites/default` files
afterwards.

Regenerate the fixture when an Agency update that runs before the Telephone 2
conversion changes, and keep the rewind steps in the script in line with the
schema that update expects.
