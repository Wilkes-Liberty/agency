import { assertNever, type ProxyErrorKind } from '../types';

export function LoadingState(): JSX.Element {
  return (
    <div className="agency-triage__status" role="status">
      <p>Loading the support queue.</p>
    </div>
  );
}

export function EmptyState(): JSX.Element {
  return (
    <div className="agency-triage__status" role="status">
      <p>No tickets in this support queue.</p>
    </div>
  );
}

export function ErrorState({ kind }: { kind: ProxyErrorKind }): JSX.Element {
  return (
    <div className="agency-triage__status" role="alert">
      <p>{messageFor(kind)}</p>
    </div>
  );
}

function messageFor(kind: ProxyErrorKind): string {
  switch (kind) {
    case 'denied':
      return 'You do not have permission to read this support queue.';
    case 'not_found':
      return 'That queue or ticket was not found.';
    case 'rate_limited':
      return 'Jira asked the dashboard to wait. It will retry shortly.';
    case 'misconfigured':
      return 'The Jira connection is not configured on this site.';
    case 'unavailable':
    case 'network':
      return 'Jira is unavailable. The queue will refresh automatically.';
    default:
      return assertNever(kind);
  }
}
