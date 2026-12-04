import { describe, expect, it } from 'vitest';
import type { RepoRef } from '../domain/types.js';
import { resolveRepoFilter } from './repo-filter.js';

const API: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/api' };
const WEB: RepoRef = { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/sub/web' };
const API_ON_GITLAB: RepoRef = { forge: 'gitlab', host: 'gitlab.example.com', path: 'acme/api' };

describe('resolveRepoFilter', () => {
  it.each([
    ['acme/api', API],
    ['github.com/acme/api', API],
    ['  /GitHub.com/Acme/API/ ', API],
    ['group/sub/web', WEB],
    ['gitlab.example.com/group/sub/web', WEB],
  ])('resolves %s to the followed repository', (input, expected) => {
    expect(resolveRepoFilter(input, [API, WEB])).toEqual({ ok: true, repo: expected });
  });

  it('refuses a repository that is not followed with not-followed', () => {
    expect(resolveRepoFilter(' acme/apj ', [API, WEB])).toEqual({
      ok: false,
      code: 'not-followed',
      message: 'acme/apj is not followed. Follow it first.',
      details: { repo: 'acme/apj' },
    });
    expect(resolveRepoFilter('gitlab.example.com/acme/api', [API, WEB])).toMatchObject({
      code: 'not-followed',
    });
  });

  it('refuses an empty filter with invalid-repo', () => {
    expect(resolveRepoFilter(' / ', [API])).toMatchObject({ ok: false, code: 'invalid-repo' });
  });

  it('needs the host when several followed repositories share the path', () => {
    const followed = [API, API_ON_GITLAB];
    expect(resolveRepoFilter('acme/api', followed)).toEqual({
      ok: false,
      code: 'ambiguous-repo',
      message:
        'acme/api names several followed repositories: github.com/acme/api, gitlab.example.com/acme/api. Prefix it with its host.',
      details: { candidates: ['github.com/acme/api', 'gitlab.example.com/acme/api'] },
    });
    expect(resolveRepoFilter('gitlab.example.com/acme/api', followed)).toEqual({
      ok: true,
      repo: API_ON_GITLAB,
    });
  });
});
