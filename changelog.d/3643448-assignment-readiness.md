---
section: Added
---
Assignment offers can list required credential kinds from the `agency_credential_kind` vocabulary. Accepting an offer now checks the participant's readiness inside the acceptance transaction and refuses with `participant_not_ready` when a required credential is missing, pending, rejected, expired or not yet valid. Readiness comes from a new workforce read service, is computed on each call and is never stored. Participants can also decline an offer; a declined assignment is final and keeps its history. `agency_engagement` now depends on core Taxonomy, and an update adds the empty requirement field. Without `agency_workforce`, assignment acceptance is refused.
