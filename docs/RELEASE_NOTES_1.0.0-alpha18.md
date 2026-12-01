# Agency 1.0.0-alpha18 — release preparation

This candidate installs private client-access journals and completes their
mapped association, dispatch, acceptance and Profile replacement operations.
It also supplies hourly merchant invoice draft rules. It follows alpha17 at
`b55f706953c0ec3690e098dbf794adb960470548`.

Inventory date: 2026-12-01. Qualified runtime candidate:
`ed503b51426d9604e766c983254607e285436926`.

## Included changes

- Associate verified inbox observations without binding an identity, sending an
  invitation or granting access. Preserve exact provider identity and retry keys.
- Reserve worker fences before remote preparation. Require explicit recovery of
  unknown or expired preparation, and preserve uncertain delivery before sending.
  Old workers cannot complete a replacement fence or overwrite its outcome.
- Consume an invitation only after current principal, approval, expiry and grant
  checks, with required evidence committed atomically. Replays remain refused.
- Replace retained Profile context without changing the verified identity or
  restoring a terminal grant. Preserve original preparation retry identity and
  require fresh approval and acceptance.
- Install empty private journals with exact principal uniqueness, guarded update
  collisions, request-scoped indexes and retained-data uninstall protection.
  Composed acceptance and dispatch use a witnessed current-read transaction on
  PostgreSQL and MySQL; lost or replaced scopes refuse completion.
- Preserve opaque subject bytes in invitation status, including on databases
  whose ordinary string comparisons ignore case or trailing spaces.
- Build hourly invoice drafts with exact-second integer pricing, complete entry
  revision claims and public-only projections. Payment execution and settlement
  remain independent payment-engine responsibilities.

Canonical behavior records:
[client access](https://www.drupal.org/project/agency/issues/3637790) and
[engagement and time](https://www.drupal.org/project/agency/issues/3637791).
See the compiled [changelog](../CHANGELOG.md).

## Qualification and adoption

Portable storage qualification covers association, acceptance, fenced dispatch,
Profile replacement and installed journals on PostgreSQL with Drupal 10.6 and
11.4 and on MySQL with Drupal 11.4. The installed lifecycle passes four cases
with 66 assertions on PostgreSQL and 67 on MySQL. It covers evidence rollback,
replay, uncertain-delivery refusal, exact Unicode and trailing-space principals,
long delivery references, transaction loss, update collisions and protected
removal. The invitation reader passes nine cases and 60 assertions on each of
those lanes. PHP standards and static analysis pass for the source changes.

The downloaded Composer candidate has 457 matching runtime/configuration files
and changes no unrelated locked dependency. The composed host run collected
166 cases and 3,225 assertions, with four external cases skipped. It found two
simulation-message compatibility regressions in the host adapter. After fixing
that adapter, the affected refusal and invitation-status paths pass nine cases
and 84 assertions. The remaining full-run cases are unchanged. The separate
disposable external contract passes four cases and 94 assertions; invoice
integration passes three cases and 76 assertions. These are composed synthetic
qualifications, not production acceptance.

The final preparation must pass the supported matrix, required checks and review.
Its downloaded archive must match this qualified runtime before tagging.

Empty journal installation creates no identity, grants no access and sends no
message. It does not register time or CRM entity providers, copy existing host
records, enable dormant host modules or transfer authority. Protected historical
transfer and the remaining installed-provider probes require their own evidence.
Agency owns invoice creation and lifecycle; clients may supply Moneta or another
payment engine through the independent integration boundary.
