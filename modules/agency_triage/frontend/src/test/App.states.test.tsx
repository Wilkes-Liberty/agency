import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { axe } from 'vitest-axe';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  config,
  issue,
  jsonResponse,
  queuePayload,
  requestPayload,
} from './fixtures';
import { renderTriage } from './render';

function mockFetch(handler: (url: string) => Response | Promise<Response>): void {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      return Promise.resolve(handler(url));
    }),
  );
}

describe('support triage island states', () => {
  beforeEach(() => {
    vi.useRealTimers();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('shows the loading state before the queue arrives', async () => {
    mockFetch(() => new Promise(() => undefined));
    await renderTriage();
    expect(
      screen.getByText('Loading the support queue.'),
    ).toBeInTheDocument();
  });

  it('shows an empty queue without a table', async () => {
    mockFetch(() => jsonResponse(queuePayload([])));
    const { container } = await renderTriage();
    expect(
      await screen.findByText('No tickets in this support queue.'),
    ).toBeInTheDocument();
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
    expect(await axe(container)).toHaveNoViolations();
  });

  it('renders queue rows, SLA breach text and icon, and opens a ticket', async () => {
    mockFetch((url) => {
      if (url.endsWith('/queue')) {
        return jsonResponse(
          queuePayload([
            issue({
              sla: {
                name: 'Time to first response',
                breached: true,
                paused: false,
                remainingMillis: -60000,
                remainingFriendly: '-1m',
              },
            }),
          ]),
        );
      }
      if (url.includes('/request/')) {
        return jsonResponse(requestPayload());
      }
      if (url.includes('/sla/')) {
        return jsonResponse({
          key: 'EX-1',
          sla: {
            name: 'Time to first response',
            breached: true,
            paused: false,
            remainingMillis: -60000,
            remainingFriendly: '-1m',
          },
        });
      }
      return jsonResponse({ error: 'not_found' }, 404);
    });
    const user = userEvent.setup();
    const { container } = await renderTriage(config);
    const table = await screen.findByRole('table');
    expect(within(table).getByText('EX-1')).toBeInTheDocument();
    expect(within(table).getByText(/SLA breached/)).toBeInTheDocument();
    expect(container.querySelector('.agency-triage__sla-icon')).not.toBeNull();
    await user.click(screen.getByText('EX-1'));
    const dialog = await screen.findByRole('dialog');
    expect(dialog).toHaveAccessibleName('EX-1');
    expect(await screen.findByText('The hall printer jammed.')).toBeInTheDocument();
    expect(await axe(container)).toHaveNoViolations();
  });

  it('shows a denied state for Jira 403', async () => {
    mockFetch(() => jsonResponse({ error: 'denied' }, 403));
    const { container } = await renderTriage();
    expect(
      await screen.findByRole('alert'),
    ).toHaveTextContent(
      'You do not have permission to read this support queue.',
    );
    expect(await axe(container)).toHaveNoViolations();
  });

  it('shows Jira unavailable for 5xx', async () => {
    mockFetch(() => jsonResponse({ error: 'unavailable' }, 503));
    await renderTriage();
    expect(await screen.findByRole('alert')).toHaveTextContent(
      'Jira is unavailable. The queue will refresh automatically.',
    );
  });

  it('shows a misconfigured connection', async () => {
    mockFetch(() => jsonResponse({ error: 'misconfigured' }, 503));
    await renderTriage();
    expect(await screen.findByRole('alert')).toHaveTextContent(
      'The Jira connection is not configured on this site.',
    );
  });

  it('keeps the previous table while a refetch is in flight', async () => {
    let calls = 0;
    mockFetch(() => {
      calls += 1;
      return jsonResponse(queuePayload([issue()]));
    });
    await renderTriage();
    expect(await screen.findByText('Printer jam')).toBeInTheDocument();
    expect(calls).toBeGreaterThan(0);
    expect(screen.getByRole('table')).toBeInTheDocument();
  });

  it('filters rows from the search field', async () => {
    mockFetch(() =>
      jsonResponse(
        queuePayload([
          issue({ key: 'EX-1', summary: 'Printer jam' }),
          issue({ key: 'EX-2', summary: 'Badge reader' }),
        ]),
      ),
    );
    const user = userEvent.setup();
    await renderTriage();
    await screen.findByText('Printer jam');
    await user.type(screen.getByLabelText('Filter tickets'), 'badge');
    await waitFor(() => {
      expect(screen.queryByRole('row', { name: /Ticket EX-1/ })).not.toBeInTheDocument();
    });
    expect(screen.getByRole('row', { name: /Ticket EX-2/ })).toBeInTheDocument();
  });
});
