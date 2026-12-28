import type { SlaSummary } from '../types';

function SlaIcon(): JSX.Element {
  return (
    <svg
      className="agency-triage__sla-icon"
      viewBox="0 0 16 16"
      width="16"
      height="16"
      aria-hidden="true"
      focusable="false"
    >
      <path
        fill="currentColor"
        d="M8 1a7 7 0 1 0 0 14A7 7 0 0 0 8 1Zm0 3a.75.75 0 0 1 .75.75v4.5a.75.75 0 1 1-1.5 0v-4.5A.75.75 0 0 1 8 4Zm0 8.25A.88.88 0 1 1 8 10.5a.88.88 0 0 1 0 1.75Z"
      />
    </svg>
  );
}

export function SlaFlag({ sla }: { sla: SlaSummary | null }): JSX.Element {
  if (!sla) {
    return <span>No SLA</span>;
  }
  if (sla.breached) {
    const overdue = sla.remainingFriendly ? ` (${sla.remainingFriendly})` : '';
    return (
      <span className="agency-triage__sla agency-triage__sla--breached">
        <SlaIcon />
        <span>SLA breached{overdue}</span>
      </span>
    );
  }
  const remaining = sla.remainingFriendly || 'In progress';
  const paused = sla.paused ? ' (paused)' : '';
  return (
    <span className="agency-triage__sla">
      <span className="agency-triage__sla-ok" aria-hidden="true">
        ●
      </span>
      <span>
        {remaining}
        {paused}
      </span>
    </span>
  );
}
