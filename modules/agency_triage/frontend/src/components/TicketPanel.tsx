import { useQuery } from '@tanstack/react-query';
import { useRef } from 'react';
import { fetchRequest, fetchSla } from '../api';
import { requestQueryKey, slaQueryKey } from '../query';
import type { IslandConfig, QueueIssue } from '../types';
import { ProxyError } from '../types';
import { SlaFlag } from './SlaFlag';
import { ErrorState, LoadingState } from './StatusViews';
import { useFocusTrap } from './useFocusTrap';

type TicketPanelProps = {
  config: IslandConfig;
  issue: QueueIssue;
  onClose: () => void;
};

export function TicketPanel({
  config,
  issue,
  onClose,
}: TicketPanelProps): JSX.Element {
  const panelRef = useRef<HTMLDivElement>(null);
  useFocusTrap(true, panelRef, onClose);
  const requestQuery = useQuery({
    queryKey: requestQueryKey(config.workspaceId, issue.key),
    queryFn: ({ signal }) =>
      fetchRequest(config.requestUrlTemplate, issue.key, signal),
  });
  const slaQuery = useQuery({
    queryKey: slaQueryKey(config.workspaceId, issue.key),
    queryFn: ({ signal }) =>
      fetchSla(config.slaUrlTemplate, issue.key, signal),
  });
  const titleId = `agency-triage-ticket-${issue.key}`;
  const request = requestQuery.data;
  const sla = slaQuery.data?.sla ?? issue.sla;
  const error =
    requestQuery.error instanceof ProxyError ? requestQuery.error.kind : null;

  return (
    <div
      ref={panelRef}
      className="agency-triage__panel"
      role="dialog"
      aria-modal="true"
      aria-labelledby={titleId}
    >
      <div className="agency-triage__panel-head">
        <h2 id={titleId}>{issue.key}</h2>
        <button
          type="button"
          className="agency-triage__close"
          onClick={onClose}
        >
          Close ticket detail
        </button>
      </div>
      {requestQuery.isPending ? <LoadingState /> : null}
      {error ? <ErrorState kind={error} /> : null}
      {request ? (
        <dl className="agency-triage__detail">
          <dt>Summary</dt>
          <dd>{request.summary || issue.summary}</dd>
          <dt>Status</dt>
          <dd>{request.status || issue.status}</dd>
          <dt>Requester</dt>
          <dd>{request.requester || issue.requester}</dd>
          <dt>Request type</dt>
          <dd>{request.requestType || 'Support request'}</dd>
          <dt>Created</dt>
          <dd>{request.created || issue.created}</dd>
          <dt>SLA</dt>
          <dd>
            <SlaFlag sla={sla} />
          </dd>
          <dt>Description</dt>
          <dd>
            <p className="agency-triage__description">
              {request.description || 'No description.'}
            </p>
          </dd>
        </dl>
      ) : null}
    </div>
  );
}
