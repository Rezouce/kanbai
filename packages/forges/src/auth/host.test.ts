import { describe, expect, it } from 'vitest';
import { detectForge, resolveHost } from './host.js';

describe('resolveHost', () => {
  it('uses api.github.com for github.com', () => {
    expect(resolveHost('github', 'github.com')).toEqual({
      restBaseUrl: 'https://api.github.com',
      graphqlUrl: 'https://api.github.com/graphql',
    });
  });

  it('uses /api/v3 and /api/graphql on GitHub Enterprise Server', () => {
    expect(resolveHost('github', 'github.example.com')).toEqual({
      restBaseUrl: 'https://github.example.com/api/v3',
      graphqlUrl: 'https://github.example.com/api/graphql',
    });
  });

  it('uses /api/v4 on GitLab, public or self-managed, without GraphQL', () => {
    expect(resolveHost('gitlab', 'gitlab.com')).toEqual({
      restBaseUrl: 'https://gitlab.com/api/v4',
    });
    expect(resolveHost('gitlab', 'gitlab.example.com:8443')).toEqual({
      restBaseUrl: 'https://gitlab.example.com:8443/api/v4',
    });
  });

  it('normalizes the host', () => {
    expect(resolveHost('github', ' GitHub.com/ ').restBaseUrl).toBe('https://api.github.com');
  });

  it('rejects an empty host', () => {
    expect(() => resolveHost('gitlab', '  ')).toThrow('The forge host is empty.');
  });
});

describe('detectForge', () => {
  it('knows the two public hosts', () => {
    expect(detectForge('github.com')).toBe('github');
    expect(detectForge('GitLab.com')).toBe('gitlab');
  });

  it('returns null for a self-hosted host', () => {
    expect(detectForge('gitlab.example.com')).toBeNull();
    expect(detectForge('github.example.com')).toBeNull();
  });
});
