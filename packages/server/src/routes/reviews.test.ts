import { describe, expect, it } from 'vitest';
import type { FakeForgeSeed } from '@kanbai/core';
import { REPO, REPO_PATH, SEED, errorOf, jsonOf, testApi } from '../../test/api-harness.js';

const seed: FakeForgeSeed = {
  ...SEED,
  repos: (SEED.repos ?? []).map((repo) =>
    repo.path === REPO_PATH
      ? {
          ...repo,
          pullRequests: [
            {
              number: 1,
              title: 'Add the export',
              author: 'alice',
              createdAt: '2026-11-04T09:00:00Z',
              approvedBy: ['bob'],
              approved: true,
            },
            { number: 2, title: 'Fix the login', author: 'bob', createdAt: '2026-11-03T09:00:00Z' },
            { number: 3, title: 'A draft', author: 'bob', draft: true },
            { number: 4, title: 'Mine', author: 'me' },
            { number: 5, title: 'Approved by me', author: 'bob', approvedBy: ['me'] },
          ],
        }
      : repo,
  ),
};

describe('GET /api/reviews', () => {
  it('lists the merge requests the user has not approved, oldest first', async () => {
    const api = await testApi({ seed });
    const response = await api.get('/api/reviews');
    expect(response.status).toBe(200);
    expect(await jsonOf(response)).toEqual({
      items: [
        {
          ref: `${REPO_PATH}!2`,
          repo: REPO,
          number: 2,
          title: 'Fix the login',
          url: `https://${REPO.host}/${REPO_PATH}/-/merge_requests/2`,
          author: 'bob',
          createdAt: '2026-11-03T09:00:00Z',
          updatedAt: '2026-11-03T09:00:00Z',
          approvedBy: [],
          approved: false,
        },
        expect.objectContaining({ ref: `${REPO_PATH}!1`, approvedBy: ['bob'], approved: true }),
      ],
      warnings: [],
    });
  });

  it('hides the ones with enough approvals with ?hideApproved=true', async () => {
    const api = await testApi({ seed });
    const { items } = await jsonOf<{ items: { ref: string }[] }>(
      await api.get('/api/reviews?hideApproved=true'),
    );
    expect(items.map((item) => item.ref)).toEqual([`${REPO_PATH}!2`]);
  });

  it('refuses an unknown parameter or value with 400', async () => {
    const api = await testApi({ seed });
    for (const query of ['?hideApproved=yes', '?draft=true']) {
      const response = await api.get(`/api/reviews${query}`);
      expect(response.status).toBe(400);
      expect((await errorOf(response)).code).toBe('invalid-request');
    }
  });
});
