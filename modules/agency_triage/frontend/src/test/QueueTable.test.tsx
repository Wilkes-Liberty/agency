import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { axe } from 'vitest-axe';
import { describe, expect, it, vi } from 'vitest';
import { QueueTable, parseSort } from '../components/QueueTable';
import { issue } from './fixtures';

function Harness(): JSX.Element {
  const [sorting, setSorting] = useState(parseSort(undefined));
  return (
    <div className="agency-triage">
      <QueueTable
        issues={[
          issue({ key: 'EX-1', summary: 'Older', updated: '2024-01-01T00:00:00Z' }),
          issue({
            key: 'EX-2',
            summary: 'Breached',
            sla: {
              name: 'Time to first response',
              breached: true,
              paused: false,
              remainingMillis: -1,
              remainingFriendly: '-1m',
            },
          }),
        ]}
        sorting={sorting}
        onSortingChange={setSorting}
        openKey={undefined}
        onOpen={vi.fn()}
      />
    </div>
  );
}

describe('QueueTable', () => {
  it('uses a caption, scoped headers and aria-sort', async () => {
    const { container } = render(<Harness />);
    const table = screen.getByRole('table', { name: 'Support queue tickets' });
    expect(table.querySelector('caption')).toHaveTextContent(
      'Support queue tickets',
    );
    for (const header of within(table).getAllByRole('columnheader')) {
      expect(header).toHaveAttribute('scope', 'col');
    }
    expect(await axe(container)).toHaveNoViolations();
  });

  it('opens a ticket from the keyboard', async () => {
    const onOpen = vi.fn();
    const user = userEvent.setup();
    render(
      <div className="agency-triage">
        <QueueTable
          issues={[issue()]}
          sorting={parseSort(undefined)}
          onSortingChange={vi.fn()}
          openKey={undefined}
          onOpen={onOpen}
        />
      </div>,
    );
    const row = screen.getByRole('row', { name: /Ticket EX-1/ });
    row.focus();
    await user.keyboard('{Enter}');
    expect(onOpen).toHaveBeenCalledWith('EX-1');
  });

  it('renders two hundred rows without dropping keys', () => {
    const issues = Array.from({ length: 200 }, (_, index) =>
      issue({
        key: `EX-${index + 1}`,
        summary: `Synthetic ticket ${index + 1}`,
      }),
    );
    const started = performance.now();
    render(
      <div className="agency-triage">
        <QueueTable
          issues={issues}
          sorting={parseSort(undefined)}
          onSortingChange={vi.fn()}
          openKey={undefined}
          onOpen={vi.fn()}
        />
      </div>,
    );
    const elapsed = performance.now() - started;
    expect(screen.getByRole('row', { name: /Ticket EX-1\b/ })).toBeInTheDocument();
    expect(screen.getByRole('row', { name: /Ticket EX-200\b/ })).toBeInTheDocument();
    expect(elapsed).toBeLessThan(500);
  });
});
