import { describe, expect, it } from 'vitest';
import { DEFAULT_PORT, describeServer } from './index.js';

describe('@kanbai/server', () => {
  it('listens on 127.0.0.1 with the default port', () => {
    expect(DEFAULT_PORT).toBe(4242);
    expect(describeServer()).toBe(
      'KanbAI server on http://127.0.0.1:4242 (forges: github, gitlab)',
    );
  });
});
