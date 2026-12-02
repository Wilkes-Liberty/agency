---
section: Added
---

- Add optional native person-contact create and update commands with current
  actor and owner bindings, ordinary-field limits, revision checks and required
  transactional evidence. Explicit composition must install the same instance
  as the contact write guard; direct saves remain denied outside its operation.
- Reuse commercial validation and save rules with the native split merge edge.
  Require shared identity storage on the command connection, reject changed
  transaction scopes and verify approved fields against stored base and revision
  rows before commit. Keep successful creation observable if later cache cleanup
  fails. No default writer, authority transfer or production fence is enabled.
