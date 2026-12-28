import {
  ProxyError,
  type ProxyErrorKind,
  type QueuePayload,
  type RequestPayload,
  type SlaPayload,
} from './types';
import { issueUrl } from './config';

function parseRetryAfter(header: string | null): number | null {
  if (!header) {
    return null;
  }
  if (/^[0-9]+$/.test(header)) {
    return Number(header) * 1000;
  }
  return null;
}

function kindFromStatus(status: number, bodyKind: string | undefined): ProxyErrorKind {
  if (bodyKind === 'denied' || status === 401 || status === 403) {
    return 'denied';
  }
  if (bodyKind === 'not_found' || status === 404) {
    return 'not_found';
  }
  if (bodyKind === 'rate_limited' || status === 429) {
    return 'rate_limited';
  }
  if (bodyKind === 'misconfigured') {
    return 'misconfigured';
  }
  return 'unavailable';
}

export async function apiGet<T>(url: string, signal?: AbortSignal): Promise<T> {
  let response: Response;
  try {
    response = await fetch(url, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      throw error;
    }
    throw new ProxyError('network', 0);
  }
  const retryAfterMs = parseRetryAfter(response.headers.get('Retry-After'));
  if (!response.ok) {
    let bodyKind: string | undefined;
    try {
      const body = (await response.json()) as { error?: string };
      bodyKind = body.error;
    } catch {
      bodyKind = undefined;
    }
    throw new ProxyError(
      kindFromStatus(response.status, bodyKind),
      response.status,
      retryAfterMs,
    );
  }
  return (await response.json()) as T;
}

export function fetchQueue(
  url: string,
  signal?: AbortSignal,
): Promise<QueuePayload> {
  return apiGet<QueuePayload>(url, signal);
}

export function fetchRequest(
  template: string,
  key: string,
  signal?: AbortSignal,
): Promise<RequestPayload> {
  return apiGet<RequestPayload>(issueUrl(template, key), signal);
}

export function fetchSla(
  template: string,
  key: string,
  signal?: AbortSignal,
): Promise<SlaPayload> {
  return apiGet<SlaPayload>(issueUrl(template, key), signal);
}
