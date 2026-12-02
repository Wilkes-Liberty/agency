---
section: Added
---

- Add optional organization-contact create and update commands that save one
  Organization root and matching private commerce revision atomically, with
  separate access checks and required transactional evidence. Private labels
  never automatically become shareable names. No default writer is enabled.
- Preserve selected history and existing client bindings, reject incomplete
  merge bindings, and verify stored root/component values before commit.
  Share transaction and storage verification with person-contact commands.
