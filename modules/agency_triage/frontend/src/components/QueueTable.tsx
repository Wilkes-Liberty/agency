import {
  createColumnHelper,
  flexRender,
  getCoreRowModel,
  getSortedRowModel,
  useReactTable,
  type SortingState,
} from '@tanstack/react-table';
import type { KeyboardEvent } from 'react';
import type { QueueIssue } from '../types';
import { SlaFlag } from './SlaFlag';

const helper = createColumnHelper<QueueIssue>();

const columns = [
  helper.accessor('key', { header: 'Key', cell: (info) => info.getValue() }),
  helper.accessor('summary', {
    header: 'Summary',
    cell: (info) => info.getValue(),
  }),
  helper.accessor('status', {
    header: 'Status',
    cell: (info) => info.getValue(),
  }),
  helper.accessor('requester', {
    header: 'Requester',
    cell: (info) => info.getValue(),
  }),
  helper.accessor('created', {
    header: 'Created',
    cell: (info) => formatTime(info.getValue()),
  }),
  helper.accessor('updated', {
    header: 'Updated',
    cell: (info) => formatTime(info.getValue()),
  }),
  helper.accessor('sla', {
    header: 'SLA remaining',
    enableSorting: true,
    sortingFn: (a, b) => slaSort(a.original.sla, b.original.sla),
    cell: (info) => <SlaFlag sla={info.getValue()} />,
  }),
];

function slaSort(
  left: QueueIssue['sla'],
  right: QueueIssue['sla'],
): number {
  const leftRank = left?.breached ? -1 : (left?.remainingMillis ?? Number.MAX_SAFE_INTEGER);
  const rightRank = right?.breached
    ? -1
    : (right?.remainingMillis ?? Number.MAX_SAFE_INTEGER);
  return leftRank - rightRank;
}

function formatTime(value: string): string {
  if (!value) {
    return '';
  }
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return value;
  }
  return new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(date);
}

function ariaSort(
  sorted: false | 'asc' | 'desc',
): 'none' | 'ascending' | 'descending' {
  if (sorted === 'asc') {
    return 'ascending';
  }
  if (sorted === 'desc') {
    return 'descending';
  }
  return 'none';
}

export function parseSort(sort: string | undefined): SortingState {
  if (!sort) {
    return [{ id: 'updated', desc: true }];
  }
  const [id, direction] = sort.split(':');
  if (!id) {
    return [{ id: 'updated', desc: true }];
  }
  return [{ id, desc: direction === 'desc' }];
}

export function serializeSort(sorting: SortingState): string | undefined {
  const first = sorting[0];
  if (!first) {
    return undefined;
  }
  return `${first.id}:${first.desc ? 'desc' : 'asc'}`;
}

type QueueTableProps = {
  issues: QueueIssue[];
  sorting: SortingState;
  onSortingChange: (sorting: SortingState) => void;
  openKey: string | undefined;
  onOpen: (key: string) => void;
};

export function QueueTable({
  issues,
  sorting,
  onSortingChange,
  openKey,
  onOpen,
}: QueueTableProps): JSX.Element {
  const table = useReactTable({
    data: issues,
    columns,
    state: { sorting },
    onSortingChange: (updater) => {
      const next = typeof updater === 'function' ? updater(sorting) : updater;
      onSortingChange(next);
    },
    getCoreRowModel: getCoreRowModel(),
    getSortedRowModel: getSortedRowModel(),
  });

  const onRowKey = (event: KeyboardEvent<HTMLTableRowElement>, key: string): void => {
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      onOpen(key);
    }
  };

  return (
    <div className="agency-triage__table-wrap">
      <table className="agency-triage__table">
        <caption>Support queue tickets</caption>
        <thead>
          {table.getHeaderGroups().map((group) => (
            <tr key={group.id}>
              {group.headers.map((header) => {
                const sorted = header.column.getIsSorted();
                const canSort = header.column.getCanSort();
                return (
                  <th
                    key={header.id}
                    scope="col"
                    aria-sort={canSort ? ariaSort(sorted) : undefined}
                  >
                    {canSort ? (
                      <button
                        type="button"
                        className="agency-triage__sort"
                        onClick={header.column.getToggleSortingHandler()}
                      >
                        {flexRender(
                          header.column.columnDef.header,
                          header.getContext(),
                        )}
                        <span className="agency-triage__sort-state">
                          {sorted === 'asc'
                            ? ' sorted ascending'
                            : sorted === 'desc'
                              ? ' sorted descending'
                              : ' sortable'}
                        </span>
                      </button>
                    ) : (
                      flexRender(
                        header.column.columnDef.header,
                        header.getContext(),
                      )
                    )}
                  </th>
                );
              })}
            </tr>
          ))}
        </thead>
        <tbody>
          {table.getRowModel().rows.map((row) => {
            const key = row.original.key;
            const selected = key === openKey;
            return (
              <tr
                key={row.id}
                tabIndex={0}
                className={
                  selected
                    ? 'agency-triage__row agency-triage__row--open'
                    : 'agency-triage__row'
                }
                aria-label={`Ticket ${key}`}
                aria-selected={selected}
                onClick={() => onOpen(key)}
                onKeyDown={(event) => onRowKey(event, key)}
              >
                {row.getVisibleCells().map((cell) => (
                  <td key={cell.id}>
                    {flexRender(cell.column.columnDef.cell, cell.getContext())}
                  </td>
                ))}
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}
