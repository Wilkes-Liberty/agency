import type {
  IslandConfig,
  QueueIssue,
  QueuePayload,
  RequestPayload,
} from '../types';

export const config: IslandConfig = {
  workspaceId: 'default',
  deskId: '1',
  queueId: '10',
  basePath: '/',
  queueUrl: '/admin/agency/triage/api/default/queue',
  requestUrlTemplate: '/admin/agency/triage/api/default/request/__KEY__',
  slaUrlTemplate: '/admin/agency/triage/api/default/sla/__KEY__',
};

export function issue(
  overrides: Partial<QueueIssue> = {},
): QueueIssue {
  return {
    key: 'EX-1',
    summary: 'Printer jam',
    status: 'Waiting for support',
    requester: 'Alex Example',
    created: '2024-01-02T10:00:00.000Z',
    updated: '2024-01-02T11:00:00.000Z',
    sla: {
      name: 'Time to first response',
      breached: false,
      paused: false,
      remainingMillis: 3600000,
      remainingFriendly: '1h',
    },
    ...overrides,
  };
}

export function queuePayload(
  issues: QueueIssue[],
): QueuePayload {
  return {
    workspaceId: 'default',
    deskId: '1',
    queueId: '10',
    issues,
    hasMore: false,
  };
}

export function requestPayload(
  overrides: Partial<RequestPayload> = {},
): RequestPayload {
  return {
    key: 'EX-1',
    summary: 'Printer jam',
    description: 'The hall printer jammed.',
    status: 'Waiting for support',
    requester: 'Alex Example',
    created: '2024-01-02T10:00:00.000Z',
    requestType: 'Get IT help',
    ...overrides,
  };
}

export function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  });
}
