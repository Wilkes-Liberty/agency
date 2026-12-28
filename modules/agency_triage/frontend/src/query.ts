import { QueryClient } from '@tanstack/react-query';
import { ProxyError, type IslandConfig, type TriageSearch } from './types';

export const QUERY_STALE_MS = 30_000;
export const QUERY_REFETCH_MS = 60_000;

export function queueQueryKey(
  config: IslandConfig,
  filters: TriageSearch['filter'],
): readonly unknown[] {
  return ['queue', config.workspaceId, config.deskId, config.queueId, filters];
}

export function requestQueryKey(
  workspaceId: string,
  key: string,
): readonly unknown[] {
  return ['request', workspaceId, key];
}

export function slaQueryKey(
  workspaceId: string,
  key: string,
): readonly unknown[] {
  return ['sla', workspaceId, key];
}

export function createTriageQueryClient(): QueryClient {
  return new QueryClient({
    defaultOptions: {
      queries: {
        staleTime: QUERY_STALE_MS,
        refetchInterval: QUERY_REFETCH_MS,
        refetchOnWindowFocus: true,
        retry: (count, error) => {
          if (!(error instanceof ProxyError)) {
            return count < 2;
          }
          switch (error.kind) {
            case 'denied':
            case 'not_found':
            case 'misconfigured':
              return false;
            case 'rate_limited':
              return count < 1;
            case 'unavailable':
            case 'network':
              return count < 2;
            default: {
              const exhaustive: never = error.kind;
              return exhaustive;
            }
          }
        },
        retryDelay: (count, error) => {
          if (
            error instanceof ProxyError &&
            error.kind === 'rate_limited' &&
            error.retryAfterMs
          ) {
            return error.retryAfterMs;
          }
          return Math.min(1000 * 2 ** count, 30_000);
        },
      },
    },
  });
}
