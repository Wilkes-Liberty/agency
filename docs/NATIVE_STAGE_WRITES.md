# Native opportunity stage movement

Status: explicitly composed native stage movement is implemented. Ordinary
updates still cannot set stage; conversion and host caller transfer remain
separate unfinished work. The failure cases below preceded implementation.

## Required behavior and failure cases

- Preserve the installed mapped PipelineTransitions contract: selected current
  revision, bounded nonblank reason, next active stage at most, backward moves
  with reason, and lost/parked holding states. A won record cannot move again;
  conversion remains the only path into won. Same-stage requests refuse.
- Recover the most recent active stage from real history when reopening a
  holding state. Holding cannot be used to skip an unfinished stage. Freeze and
  verify the historical stage used in that decision through completion.
- Require explicit current transition permission independently of ordinary
  edit and parent/reference permissions. Preserve agent-specific target policy.
  Optional composition defaults to refusal; an ordinary update cannot borrow
  a transition permit or supply controlled stage fields.
- One opportunity revision, required activity/receipt, shared allocations and
  required evidence use the same connection and transaction. Failure in either
  evidence path rolls everything back. An outer caller can still roll back.
- Activity callbacks cannot mutate the saved opportunity, selected predecessor,
  referenced roots, or stage-history decision. Reauthorize and verify after all
  composed effects. No external callback may commit or perform external effects.
- Existing activity request/receipt locks are part of the composed workflow;
  the opportunity is locked before its new activity claim. Existing correction
  locks its own receipt/activity first; no transition waits on those old activity
  rows. Full host writer-fence and conversion lock ordering remain to qualify.

The installed native command journey covers progression, skip, stale and
permission refusals, holding/reopen, required activity and rollback on the
supported-floor PostgreSQL and current-core MySQL paths. It reuses the existing
journey and adds no CI job.

## Composition and final verification

`OpportunityRecords::move()` requires its optional ActivityRecords dependency
and a separate current transition policy. The activity instance must use the
exact same database, entity manager, current-account proxy and tenant identity.
An unqualified composition refuses before a write. Use PipelineWriteGuards with
those exact instances; each retains its own one-use permit.

The active Vocabulary order matches the mapped PipelineTransitions caller,
including proposal and negotiation. Reasoned backward moves remain available.
For a holding-state exit, the latest active-stage revision is locked and its
stage is checked again before commit. The abbreviated PipelineStagePolicy is
not substituted for the existing caller's rules.

Required activity is appended inside the opportunity transaction before final
opportunity callbacks. A private activity snapshot and receipt are then checked
again after those callbacks. This prevents late evidence or policy code from
committing a stage change after deleting its activity or changing its receipt.
The installed faults exercise both cases and assert rollback of opportunity,
activity, revision, receipt, evidence and identity-reservation rows.
