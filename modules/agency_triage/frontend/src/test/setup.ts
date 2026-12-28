import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach, expect, vi } from 'vitest';
import * as matchers from 'vitest-axe/matchers';

expect.extend(matchers);

afterEach(() => {
  cleanup();
});

Object.defineProperty(HTMLCanvasElement.prototype, 'getContext', {
  value: vi.fn(),
});
window.scrollTo = vi.fn();
