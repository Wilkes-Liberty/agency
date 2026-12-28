import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useNavigate, useSearch } from '@tanstack/react-router';
import { useCallback, useMemo } from 'react';
import type { SortingState } from '@tanstack/react-table';
import { fetchQueue } from './api';
import { LiveRegion } from './components/LiveRegion';
import {
  parseSort,
  QueueTable,
  serializeSort,
} from './components/QueueTable';
import { EmptyState, ErrorState, LoadingState } from './components/StatusViews';
import { TicketPanel } from './components/TicketPanel';
import { queueQueryKey } from './query';
import type { IslandConfig, QueueIssue, TriageSearch } from './types';
import { ProxyError } from './types';

export function QueuePage({ config }: { config: IslandConfig }): JSX.Element {
  const search = useSearch({ strict: false }) as TriageSearch;
  const navigate = useNavigate({ from: '/' });
  const sorting = parseSort(search.sort);
  const filter = search.filter ?? '';
  const queueQuery = useQuery({
    queryKey: queueQueryKey(config, search.filter),
    queryFn: ({ signal }) => fetchQueue(config.queueUrl, signal),
    placeholderData: keepPreviousData,
  });
  const issues = useMemo(
    () => filterIssues(queueQuery.data?.issues ?? [], filter),
    [filter, queueQuery.data?.issues],
  );
  const openIssue = issues.find((issue) => issue.key === search.ticket);

  const setSort = useCallback(
    (next: SortingState) => {
      void navigate({
        search: (current) => ({ ...current, sort: serializeSort(next) }),
      });
    },
    [navigate],
  );
  const openTicket = useCallback(
    (key: string) => {
      void navigate({
        search: (current) => ({ ...current, ticket: key }),
      });
    },
    [navigate],
  );
  const closeTicket = useCallback(() => {
    void navigate({
      search: (current) => ({ ...current, ticket: undefined }),
    });
  }, [navigate]);

  const error =
    queueQuery.error instanceof ProxyError ? queueQuery.error.kind : null;
  const showTable = issues.length > 0;
  const showEmpty =
    queueQuery.isSuccess &&
    issues.length === 0 &&
    !queueQuery.isPlaceholderData;

  return (
    <div className="agency-triage__shell">
      <div className="agency-triage__header">
        <h1>Support triage</h1>
        <p>
          Workspace {config.workspaceId}. Read-only queue. Draft replies are
          not available here.
        </p>
        <div className="agency-triage__toolbar">
          <label>
            Filter tickets
            <input
              type="search"
              value={filter}
              onChange={(event) => {
                const value = event.target.value;
                void navigate({
                  search: (current) => ({
                    ...current,
                    filter: value || undefined,
                  }),
                });
              }}
            />
          </label>
        </div>
      </div>
      <LiveRegion issues={issues} />
      {queueQuery.isPending && !queueQuery.data ? <LoadingState /> : null}
      {error ? <ErrorState kind={error} /> : null}
      {showEmpty ? <EmptyState /> : null}
      {showTable ? (
        <div className="agency-triage__layout">
          <QueueTable
            issues={issues}
            sorting={sorting}
            onSortingChange={setSort}
            openKey={search.ticket}
            onOpen={openTicket}
          />
          {openIssue ? (
            <TicketPanel
              config={config}
              issue={openIssue}
              onClose={closeTicket}
            />
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

function filterIssues(issues: QueueIssue[], filter: string): QueueIssue[] {
  const needle = filter.trim().toLowerCase();
  if (!needle) {
    return issues;
  }
  return issues.filter((issue) => {
    const haystack = [
      issue.key,
      issue.summary,
      issue.status,
      issue.requester,
    ]
      .join(' ')
      .toLowerCase();
    return haystack.includes(needle);
  });
}
