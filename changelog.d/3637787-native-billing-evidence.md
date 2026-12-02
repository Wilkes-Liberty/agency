---
section: Changed
---

- Signed billing evidence accepts explicit opportunity document-field mappings
  and verifies native provider and client UUID bindings while preserving the
  existing evidence digest and source-field defaults.
- Account storage adapters can require current authority inside every issuance,
  verification, registration and retirement transaction, including retries that
  allocate no new account number.
