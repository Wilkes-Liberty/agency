import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider } from '@tanstack/react-router';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { readConfig } from './config';
import { createTriageQueryClient } from './query';
import { createTriageRouter } from './router';
import './styles.css';

export function mountTriage(root: HTMLElement): void {
  if (root.dataset.mounted === 'true') {
    return;
  }
  root.dataset.mounted = 'true';
  const config = readConfig(root);
  const queryClient = createTriageQueryClient();
  const router = createTriageRouter(config);
  createRoot(root).render(
    <StrictMode>
      <QueryClientProvider client={queryClient}>
        <RouterProvider router={router} />
      </QueryClientProvider>
    </StrictMode>,
  );
}

const el = document.getElementById('agency-triage-root');
if (el) {
  mountTriage(el);
}
