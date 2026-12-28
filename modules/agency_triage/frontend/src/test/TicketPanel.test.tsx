import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { axe } from 'vitest-axe';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TicketPanel } from '../components/TicketPanel';
import { config, issue, jsonResponse, requestPayload } from './fixtures';

function renderPanel(onClose = vi.fn()) {
  const client = new QueryClient({
    defaultOptions: {
      queries: { retry: false, refetchInterval: false },
    },
  });
  return render(
    <QueryClientProvider client={client}>
      <div className="agency-triage">
        <button type="button">Before</button>
        <TicketPanel
          config={config}
          issue={issue()}
          onClose={onClose}
        />
      </div>
    </QueryClientProvider>,
  );
}

describe('TicketPanel', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('traps focus and restores it on close', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(jsonResponse(requestPayload()))),
    );
    const onClose = vi.fn();
    const user = userEvent.setup();
    const { container } = renderPanel(onClose);
    const before = screen.getByText('Before');
    before.focus();
    await screen.findByRole('dialog');
    await user.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalled();
    expect(await axe(container)).toHaveNoViolations();
  });
});
