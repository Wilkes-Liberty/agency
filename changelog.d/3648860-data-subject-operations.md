---
section: Added
---
For #3648860 the new Agency Data Subject Operations module locates, exports and erases one person's commercial contact data in one tenant. Drush commands `agency:data-subject:locate`, `:export` and `:erase` require the restricted "Perform data-subject operations" permission, an explicit tenant and a named operator. Matching covers current and revision rows by normalized email or E.164 phone. Erasure is a dry run unless executed, redacts current and revision rows and the derived-phone ledger, skips contacts under configured legal hold and refuses when holds cannot be read. Every operation writes a receipt without personal values and appends it to Audit Chain. See `docs/DATA_SUBJECT_OPERATIONS.md` for coverage limits.
