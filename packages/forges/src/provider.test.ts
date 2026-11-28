import { describe, expect, it } from 'vitest';
import type { TokenProvider } from './auth/token.js';
import { createForgeProvider } from './provider.js';

function setup() {
  const requests: { url: string; authorization: string | null }[] = [];
  const tokenRequests: string[] = [];
  const tokenProvider: TokenProvider = {
    getToken: (forge, host) => {
      tokenRequests.push(`${forge} ${host}`);
      return Promise.resolve(`token-for-${host}`);
    },
    clearCache: () => undefined,
  };
  const provider = createForgeProvider({
    tokenProvider,
    fetch: (url, init) => {
      requests.push({ url, authorization: new Headers(init.headers).get('authorization') });
      return Promise.resolve(
        Response.json({ id: 1, login: 'alice', username: 'alice', name: 'Alice', avatar_url: '' }),
      );
    },
  });
  return { provider, requests, tokenRequests };
}

describe('createForgeProvider', () => {
  it('gives a GitHub client for a GitHub host, with the token of that host', async () => {
    const { provider, requests, tokenRequests } = setup();
    const client = provider('github', 'GitHub.com');
    expect(client.forge).toBe('github');
    expect(client.host).toBe('github.com');
    await expect(client.getCurrentUser()).resolves.toMatchObject({ login: 'alice' });
    expect(tokenRequests).toEqual(['github github.com']);
    expect(requests).toEqual([
      { url: 'https://api.github.com/user', authorization: 'Bearer token-for-github.com' },
    ]);
  });

  it('gives a GitLab client for a GitLab host', async () => {
    const { provider, requests } = setup();
    const client = provider('gitlab', 'gitlab.example.com');
    expect(client.forge).toBe('gitlab');
    await expect(client.getCurrentUser()).resolves.toMatchObject({ login: 'alice' });
    expect(requests[0]?.url).toBe('https://gitlab.example.com/api/v4/user');
  });

  it('keeps one client per forge kind and host', () => {
    const { provider } = setup();
    expect(provider('github', 'github.com')).toBe(provider('github', 'GITHUB.COM'));
    expect(provider('github', 'ghe.example.com')).not.toBe(provider('github', 'github.com'));
  });
});
