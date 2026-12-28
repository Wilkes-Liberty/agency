import {
  createRootRouteWithContext,
  createRoute,
  createRouter,
  Outlet,
  useRouteContext,
  type RouterHistory,
} from '@tanstack/react-router';
import { QueuePage } from './QueuePage';
import type { IslandConfig, TriageSearch } from './types';

export type RouterContext = {
  config: IslandConfig;
};

function validateSearch(search: Record<string, unknown>): TriageSearch {
  return {
    ticket: typeof search.ticket === 'string' ? search.ticket : undefined,
    sort: typeof search.sort === 'string' ? search.sort : undefined,
    filter: typeof search.filter === 'string' ? search.filter : undefined,
  };
}

export const rootRoute = createRootRouteWithContext<RouterContext>()({
  component: Outlet,
});

function IndexRoute(): JSX.Element {
  const { config } = useRouteContext({ from: '__root__' });
  return <QueuePage config={config} />;
}

export const indexRoute = createRoute({
  getParentRoute: () => rootRoute,
  path: '/',
  validateSearch,
  component: IndexRoute,
});

const routeTree = rootRoute.addChildren([indexRoute]);

export function createTriageRouter(
  config: IslandConfig,
  history?: RouterHistory,
) {
  return createRouter({
    routeTree,
    basepath: config.basePath || '/',
    context: { config },
    defaultPreload: false,
    trailingSlash: 'never',
    ...(history ? { history } : {}),
  });
}

declare module '@tanstack/react-router' {
  interface Register {
    router: ReturnType<typeof createTriageRouter>;
  }
}
