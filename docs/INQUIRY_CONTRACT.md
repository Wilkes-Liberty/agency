# Configured inquiry contracts

`agency_intake\Inquiry` accepts optional source-language intent and platform
maps as its third and fourth arguments to `errors()` and `normalize()`.
Existing callers that supply only a payload and optional product catalog retain
the built-in choices. `options()` sanitizes configured keys and labels; an empty
or wholly invalid map falls back to the supplied built-in choices. A valid
configured map is authoritative, so removed generic choices are not reintroduced.
The optional product catalog still cannot replace generic platform entries.

Hosts load their own source configuration, supply the maps and translate field
errors. Configuration language overrides must not rename staff notification
categories. Built-in intent IDs keep the stable staff label; configured extra
intent IDs use their source label. Saved-subject generation strips organization
control characters and bounds the final subject, and normalizes marketing
consent to an explicit integer.

The host applies normalization on initial save only. Historic receipt edits do
not rerun normalization. Provenance, quarantine, delivery and form selection
remain separate host adapters; this contract sends nothing.

The integration fixture uses native Webform validation and saved submission
storage to cover configured additions, removed choices, required context,
forged subject/consent replacement and preservation of historical edits.
