### Added

- Retain immutable hourly invoice drafts with exact approved entry revisions, exclusive claims, complete supersession, and current reviewer authorization. Required document presentation commits in the same transaction; retries retain the original presentation.
- Add bounded unbilled-entry, invoice-list, and revision-preview reads with field-policy checks. Invoice drafts have no payment or paid transition.

### Changed

- Install empty invoice and claim stores during upgrade, refusing pre-existing storage without qualified ownership and preserving existing time history.
