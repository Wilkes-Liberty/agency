import { QueryClientProvider } from '@tanstack/react-query';
import {
  RouterProvider,
  createMemoryHistory,
} from '@tanstack/react-router';
import { render, type RenderResult } from '@testing-library/react';
import { createTriageQueryClient } from '../query';
import { createTriageRouter } from '../router';
import type { IslandConfig } from '../types';
import { config as defaultConfig } from './fixtures';

export async function renderTriage(
  config: IslandConfig = defaultConfig,
  search = '',
): Promise<RenderResult> {
  const queryClient = createTriageQueryClient();
  queryClient.setDefaultOptions({
    queries: {
      retry: false,
      refetchInterval: false,
      refetchOnWindowFocus: false,
    },
  });
  const history = createMemoryHistory({
    initialEntries: [`/${search}`.replace('//', '/')],
  });
  const router = createTriageRouter(config, history);
  await router.load();
  return render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
}
