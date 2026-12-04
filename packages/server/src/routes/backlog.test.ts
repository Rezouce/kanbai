import { describe, expect, it } from 'vitest';
import { REPO, errorOf, jsonOf, testApi } from '../../test/api-harness.js';

interface Backlog {
  items: { number: number; repo: unknown; status: string; anomalies: unknown[] }[];
  warnings: unknown[];
}

async function numbers(query = ''): Promise<number[]> {
  const api = await testApi();
  const response = await api.get(`/api/backlog${query}`);
  expect(response.status).toBe(200);
  return (await jsonOf<Backlog>(response)).items.map((item) => item.number);
}

describe('GET /api/backlog', () => {
  it('lists the open tasks in backlog order: priority, then creation date', async () => {
    const api = await testApi();
    const response = await api.get('/api/backlog');
    expect(response.status).toBe(200);
    const backlog = await jsonOf<Backlog>(response);
    expect(backlog.items.map((item) => item.number)).toEqual([1, 2, 3]);
    expect(backlog.items[0]).toMatchObject({ repo: REPO, status: 'todo' });
    expect(backlog.warnings).toEqual([]);
  });

  it.each([
    ['?repo=group/sub/web', [1, 2, 3]],
    ['?repo=gitlab.example.com/group/other', []],
    ['?type=bugfix', [1]],
    ['?type=', [3]],
    ['?type=bugfix&type=feature-development', [1, 2]],
    ['?priority=high', [1]],
    ['?priority=high&priority=normal', [1, 2, 3]],
    ['?status=todo', [1, 2, 3]],
    ['?status=in-progress', []],
    ['?assignee=alice', [2]],
    ['?assignee=', [1, 3]],
    ['?blocked=true', [3]],
    ['?blocked=false', [1, 2]],
    ['?ready=true', [1]],
    ['?sprint=4', [2]],
    ['?anomalies=true', [3]],
    ['?anomalies=false', [1, 2, 3]],
    ['?priority=normal&assignee=', [3]],
  ])('filters with %s', async (query, expected) => {
    expect(await numbers(query)).toEqual(expected);
  });

  it.each([
    ['?sort=priority', [1, 2, 3]],
    ['?sort=newest', [3, 2, 1]],
    ['?sort=oldest', [1, 2, 3]],
    ['?sort=newest&type=bugfix&type=', [3, 1]],
  ])('sorts with %s', async (query, expected) => {
    expect(await numbers(query)).toEqual(expected);
  });

  it('refuses a sort it does not know with 400 invalid-request', async () => {
    const api = await testApi();
    const response = await api.get('/api/backlog?sort=title');
    expect(response.status).toBe(400);
    const error = await errorOf(response);
    expect(error.code).toBe('invalid-request');
    const { issues } = error.details as { issues: { path: string }[] };
    expect(issues.map((issue) => issue.path)).toEqual(['query.sort']);
  });

  it('refuses a value outside the allowed ones with 400 invalid-request', async () => {
    const api = await testApi();
    const response = await api.get('/api/backlog?priority=high&priority=urgent&sprint=0');
    expect(response.status).toBe(400);
    const error = await errorOf(response);
    expect(error.code).toBe('invalid-request');
    const { issues } = error.details as { issues: { path: string }[] };
    expect(issues.map((issue) => issue.path)).toEqual(['query.priority.1', 'query.sprint.0']);
  });

  it.each(['done', 'abandoned'])(
    'refuses status=%s with 400 invalid-request: closed tasks are not in the backlog',
    async (status) => {
      const api = await testApi();
      const response = await api.get(`/api/backlog?status=todo&status=${status}`);
      expect(response.status).toBe(400);
      const error = await errorOf(response);
      expect(error.code).toBe('invalid-request');
      const { issues } = error.details as { issues: { path: string }[] };
      expect(issues.map((issue) => issue.path)).toEqual(['query.status.1']);
    },
  );

  it('refuses a query parameter it does not know, so a typo does not drop a filter', async () => {
    const api = await testApi();
    const response = await api.get('/api/backlog?sprint=4&assigne=me');
    expect(response.status).toBe(400);
    const error = await errorOf(response);
    expect(error.code).toBe('invalid-request');
    expect(error.message).toContain('assigne');
  });
});
