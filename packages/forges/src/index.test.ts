import { describe, expect, it } from 'vitest';
import { FORGE_KINDS, USER_AGENT } from './index.js';

describe('@kanbai/forges', () => {
  it('supports GitHub and GitLab', () => {
    expect(FORGE_KINDS).toEqual(['github', 'gitlab']);
  });

  it('identifies itself with the product name from @kanbai/core', () => {
    expect(USER_AGENT).toBe('KanbAI');
  });
});
