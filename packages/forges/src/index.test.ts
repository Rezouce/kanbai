import { describe, expect, it } from 'vitest';
import { FORGE_KINDS, USER_AGENT, detectForge, parseRepoUrl, resolveHost } from './index.js';

describe('@kanbai/forges', () => {
  it('supports GitHub and GitLab', () => {
    expect(FORGE_KINDS).toEqual(['github', 'gitlab']);
  });

  it('identifies itself with the product name from @kanbai/core', () => {
    expect(USER_AGENT).toBe('KanbAI');
  });

  it('resolves a pasted repository URL to its forge and API', () => {
    const { host, path } = parseRepoUrl('git@github.com:acme/api.git');
    const forge = detectForge(host);

    expect({ host, path, forge }).toEqual({
      host: 'github.com',
      path: 'acme/api',
      forge: 'github',
    });
    expect(forge && resolveHost(forge, host).restBaseUrl).toBe('https://api.github.com');
  });
});
