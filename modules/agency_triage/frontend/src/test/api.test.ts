import { describe, expect, it } from 'vitest';
import { queueQueryKey, requestQueryKey, slaQueryKey } from '../query';
import { config } from './fixtures';

describe('query keys', () => {
  it('include the workspace id on every resource', () => {
    expect(queueQueryKey(config, 'printer')).toEqual([
      'queue',
      'default',
      '1',
      '10',
      'printer',
    ]);
    expect(requestQueryKey('default', 'EX-1')).toEqual([
      'request',
      'default',
      'EX-1',
    ]);
    expect(slaQueryKey('default', 'EX-1')).toEqual(['sla', 'default', 'EX-1']);
  });
});
