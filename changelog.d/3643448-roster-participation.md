---
section: Added
---
`agency_roster` stores roster participation and implements `joinRoster`, `pauseParticipation`, `resumeParticipation` and `departRoster`. Each transition appends a revision with its state, actor, reason and effective date. Joining requires a Discovery relationship that moved forward with an active entitlement. Pausing changes no access. Departure queues an offboarding handoff intent and leaves open obligations alone. Transition reason codes use an optional taxonomy vocabulary that ships without terms.
