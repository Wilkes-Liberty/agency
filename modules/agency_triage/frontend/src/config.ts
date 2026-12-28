import type { IslandConfig } from './types';

export function readConfig(root: HTMLElement): IslandConfig {
  return {
    workspaceId: root.dataset.workspaceId ?? 'default',
    deskId: root.dataset.deskId ?? '',
    queueId: root.dataset.queueId ?? '',
    basePath: root.dataset.basePath ?? '/admin/agency/triage',
    queueUrl: root.dataset.apiQueue ?? '',
    requestUrlTemplate: root.dataset.apiRequest ?? '',
    slaUrlTemplate: root.dataset.apiSla ?? '',
  };
}

export function issueUrl(template: string, key: string): string {
  return template.replace('__KEY__', encodeURIComponent(key));
}
