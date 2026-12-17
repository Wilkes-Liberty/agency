---
section: Added
---
The optional `agency_credential` module stores credential claims and append-only verification decisions. Participants submit and renew their own claims with a File Gate evidence reference and version digest; verifiers who did not submit the claim verify or reject the current evidence; maintenance expires claims after their validity window. Renewals and expiry keep earlier revisions and decisions. Credential kinds come from a shipped, empty taxonomy vocabulary; a kind can be flagged to accept only a reference to the authoritative system's answer, as for clearances. A read service reports the current verification state for later readiness checks. Enabling the module creates no records and grants no access.
