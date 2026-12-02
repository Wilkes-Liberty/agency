---
section: Added
---

- Add explicitly composed native opportunity create/edit commands with current
  policy, typed contact references and required transactional evidence.

- Refuse unqualified native pipeline saves; preserve controlled state and verify
  stored history, ordered fields and independent provider identities after callbacks.

Person edits now verify the selected preceding revision after callbacks.
Opportunity edits also freeze its numeric identity, so a retained callback
object cannot redirect history verification to another revision.
