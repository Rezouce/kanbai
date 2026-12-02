import { describe, expect, it } from 'vitest';
import { emptyUserConfig, type UserConfig, type UserConfigStore } from '../config/user-config.js';
import type { ForgeKind, RepoRef } from '../domain/types.js';
import { ForgeAuthError } from '../forge/errors.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import type { FakePullRequestSeed } from '../forge/fake-forge-seed.js';
import type { ForgeClient } from '../forge/forge-client.js';
import { createReviewService } from './reviews.js';

const API: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/api' };
const WEB: RepoRef = { forge: 'gitlab', host: 'gitlab.com', path: 'group/web' };
const MISSING: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/missing' };

const day = (n: number): string => `2026-11-${String(n).padStart(2, '0')}T09:00:00.000Z`;

function memoryStore(initial: UserConfig): UserConfigStore {
  let current = initial;
  return {
    read: () => Promise.resolve(current),
    write: (config) => {
      current = config;
      return Promise.resolve();
    },
  };
}

function setup(
  api: readonly FakePullRequestSeed[],
  web: readonly FakePullRequestSeed[] = [],
  repos: readonly RepoRef[] = [API, WEB],
) {
  const github = createFakeForge({
    forge: 'github',
    host: 'github.com',
    repos: [{ path: 'acme/api', pullRequests: [...api] }],
  });
  const gitlab = createFakeForge({
    forge: 'gitlab',
    host: 'gitlab.com',
    repos: [{ path: 'group/web', pullRequests: [...web] }],
  });
  const forges: Record<ForgeKind, FakeForge> = { github, gitlab };
  const service = createReviewService({
    config: memoryStore({ ...emptyUserConfig(), repos: [...repos] }),
    forgeProvider: (forge) => forges[forge],
  });
  return { service, github, gitlab };
}

describe('listPendingReviews', () => {
  it('lists the requests of every followed repository the user has not approved, oldest first', async () => {
    const { service } = setup(
      [
        { number: 1, title: 'Newest', author: 'bob', createdAt: day(5) },
        {
          number: 2,
          title: 'Approved by alice',
          author: 'bob',
          createdAt: day(1),
          approvedBy: ['alice'],
        },
      ],
      [{ number: 7, title: 'Merge request', author: 'carol', createdAt: day(3) }],
    );

    const { items, warnings } = await service.listPendingReviews();

    expect(warnings).toEqual([]);
    expect(items).toEqual([
      {
        ref: 'acme/api#2',
        repo: API,
        number: 2,
        title: 'Approved by alice',
        url: 'https://github.com/acme/api/pull/2',
        author: 'bob',
        createdAt: day(1),
        updatedAt: day(1),
        approvedBy: ['alice'],
        approved: false,
      },
      expect.objectContaining({
        ref: 'group/web!7',
        url: 'https://gitlab.com/group/web/-/merge_requests/7',
      }),
      expect.objectContaining({ ref: 'acme/api#1', title: 'Newest' }),
    ]);
  });

  it('leaves out drafts, the user’s own requests, the ones they approved and closed ones', async () => {
    const { service } = setup([
      { number: 1, title: 'Draft', author: 'bob', draft: true },
      { number: 2, title: 'Mine', author: 'me' },
      { number: 3, title: 'Mine, other case', author: 'ME' },
      { number: 4, title: 'Approved by me', author: 'bob', approvedBy: ['alice', 'Me'] },
      { number: 5, title: 'Merged', author: 'bob', state: 'merged' },
      { number: 6, title: 'Closed', author: 'bob', state: 'closed' },
      { number: 7, title: 'Waiting', author: 'bob' },
    ]);

    const { items } = await service.listPendingReviews();

    expect(items.map((item) => item.title)).toEqual(['Waiting']);
  });

  it('hides the requests the forge says have enough approvals, when asked', async () => {
    const { service } = setup([
      { number: 1, title: 'Enough', author: 'bob', approvedBy: ['alice'], approved: true },
      { number: 2, title: 'Not enough', author: 'bob', approvedBy: ['alice'] },
    ]);

    const all = await service.listPendingReviews();
    expect(all.items.map((item) => [item.title, item.approved])).toEqual([
      ['Enough', true],
      ['Not enough', false],
    ]);

    const hidden = await service.listPendingReviews({ hideApproved: true });
    expect(hidden.items.map((item) => item.title)).toEqual(['Not enough']);
  });

  it('reports a repository that cannot be read and lists the others', async () => {
    const { service, gitlab } = setup(
      [{ number: 1, title: 'Waiting', author: 'bob' }],
      [],
      [API, MISSING, WEB],
    );
    gitlab.listOpenChangeRequests = () =>
      Promise.reject(
        new ForgeAuthError('Not logged in to gitlab.com.', {
          forge: 'gitlab',
          host: 'gitlab.com',
          status: 401,
        }),
      );

    const { items, warnings } = await service.listPendingReviews();

    expect(items.map((item) => item.ref)).toEqual(['acme/api#1']);
    expect(warnings).toEqual([
      {
        repo: MISSING,
        code: 'repo-not-found',
        message: 'github.com/acme/missing was not found on github.com.',
      },
      {
        repo: WEB,
        code: 'unreachable',
        message: 'gitlab.com/group/web could not be read: Not logged in to gitlab.com.',
      },
    ]);
  });

  it('prefixes the reference with the host when two followed repositories share the path', async () => {
    const other = createFakeForge({
      forge: 'github',
      host: 'github.example.com',
      repos: [{ path: 'acme/api', pullRequests: [{ number: 3, author: 'bob' }] }],
    });
    const github = createFakeForge({
      forge: 'github',
      host: 'github.com',
      repos: [{ path: 'acme/api', pullRequests: [{ number: 4, author: 'bob' }] }],
    });
    const otherRepo: RepoRef = { ...API, host: 'github.example.com' };
    const service = createReviewService({
      config: memoryStore({ ...emptyUserConfig(), repos: [API, otherRepo] }),
      forgeProvider: (_forge, host): ForgeClient => (host === 'github.com' ? github : other),
    });

    const { items } = await service.listPendingReviews();

    expect(items.map((item) => item.ref).sort()).toEqual([
      'github.com/acme/api#4',
      'github.example.com/acme/api#3',
    ]);
  });

  it('is empty without followed repositories', async () => {
    const { service } = setup([], [], []);
    expect(await service.listPendingReviews()).toEqual({ items: [], warnings: [] });
  });
});
