export type SlaSummary = {
  name: string;
  breached: boolean;
  paused: boolean;
  remainingMillis: number | null;
  remainingFriendly: string;
};

export type QueueIssue = {
  key: string;
  summary: string;
  status: string;
  requester: string;
  created: string;
  updated: string;
  sla: SlaSummary | null;
};

export type QueuePayload = {
  workspaceId: string;
  deskId: string;
  queueId: string;
  issues: QueueIssue[];
  hasMore: boolean;
};

export type RequestPayload = {
  key: string;
  summary: string;
  description: string;
  status: string;
  requester: string;
  created: string;
  requestType: string;
};

export type SlaPayload = {
  key: string;
  sla: SlaSummary | null;
};

export type ProxyErrorKind =
  | 'denied'
  | 'not_found'
  | 'rate_limited'
  | 'unavailable'
  | 'misconfigured'
  | 'network';

export type TriageSearch = {
  ticket?: string;
  sort?: string;
  filter?: string;
};

export type IslandConfig = {
  workspaceId: string;
  deskId: string;
  queueId: string;
  basePath: string;
  queueUrl: string;
  requestUrlTemplate: string;
  slaUrlTemplate: string;
};

export class ProxyError extends Error {
  readonly kind: ProxyErrorKind;
  readonly status: number;
  readonly retryAfterMs: number | null;

  constructor(
    kind: ProxyErrorKind,
    status: number,
    retryAfterMs: number | null = null,
  ) {
    super(kind);
    this.name = 'ProxyError';
    this.kind = kind;
    this.status = status;
    this.retryAfterMs = retryAfterMs;
  }
}

export function assertNever(value: never): never {
  throw new Error(`Unhandled variant: ${String(value)}`);
}
