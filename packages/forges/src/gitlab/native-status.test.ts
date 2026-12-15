import { ForgeError } from '@kanbai/core';
import { describe, expect, it } from 'vitest';
import { instantSleep } from '../../test/fixture-fetch.js';
import { page, routeFetch, type RoutedRequest } from '../../test/route-fetch.js';
import { createGitLabClient } from './client.js';

/*
 * Native statuses (GitLab work item status, 18.4 or later, Premium and Ultimate): read over
 * GraphQL, set with `workItemUpdate`, their history read from the system notes.
 */

const AT = '2026-11-02T09:00:00Z';
const WEB = 'group/sub/web';
const API = '/api/v4/projects/group%2Fsub%2Fweb';

const STATUS = (n: number) => `gid://gitlab/WorkItems::Statuses::Custom::Status/${String(n)}`;
const ALLOWED = [
  { id: STATUS(1), name: 'New', category: 'triage' },
  { id: STATUS(2), name: 'In dev', category: 'in_progress' },
  { id: STATUS(3), name: 'Complete', category: 'done' },
  { id: STATUS(4), name: "Won't do", category: 'canceled' },
  { id: STATUS(5), name: 'Odd', category: 'something_new' },
];

const restIssue = (iid: number, patch: Record<string, unknown> = {}) => ({
  id: 1000 + iid,
  iid,
  project_id: 7,
  title: `Task ${String(iid)}`,
  description: null,
  state: 'opened',
  labels: ['type:bugfix'],
  assignees: [],
  author: { id: 2, username: 'bob' },
  milestone: null,
  created_at: AT,
  updated_at: AT,
  web_url: `https://gitlab.example.com/${WEB}/-/issues/${String(iid)}`,
  ...patch,
});

const restNote = (id: number, body: string, system: boolean, createdAt = AT) => ({
  id,
  body,
  system,
  author: { id: 3, username: 'alice' },
  created_at: createdAt,
  updated_at: createdAt,
});

/** The answers of a GitLab 18.4 or later, Premium unless `free`. */
function premium(request: RoutedRequest, { free = false } = {}): object | undefined {
  switch (request.operation) {
    case 'KanbaiStatusSupport':
      return { data: { workItemAllowedStatuses: { nodes: [] } } };
    case 'KanbaiNativeStatuses':
      return {
        data: {
          project: {
            workItemTypes: {
              nodes: [
                {
                  widgetDefinitions: free
                    ? [{ type: 'LABELS' }]
                    : [{ type: 'LABELS' }, { type: 'STATUS', allowedStatuses: ALLOWED }],
                },
              ],
            },
          },
        },
      };
    case 'KanbaiIssueStatuses':
      return {
        data: {
          project: {
            issues: {
              nodes: (request.variables['iids'] as string[]).map((iid) => ({
                iid,
                status: free ? null : ALLOWED[1],
              })),
            },
          },
        },
      };
    default:
      return undefined;
  }
}

function gitlab(
  route: (request: RoutedRequest) => object | Response | undefined,
  options: { nativeStatuses?: boolean } = {},
) {
  const mock = routeFetch(route);
  const client = createGitLabClient({
    host: 'gitlab.example.com',
    getToken: () => Promise.resolve('glpat-test'),
    fetch: mock.fetch,
    retry: { sleep: instantSleep([]) },
    ...options,
  });
  const graphql = (operation: string) =>
    mock.requests.filter((request) => request.operation === operation);
  return { client, requests: mock.requests, graphql };
}

describe('GitLab native status support', () => {
  it('asks the host once, and reads the status of issues read over REST', async () => {
    const { client, graphql } = gitlab((request) => {
      if (request.url.pathname === `${API}/issues/1`) return restIssue(1);
      return premium(request);
    });

    const first = await client.getIssue(WEB, 1);
    await client.getIssue(WEB, 1);

    expect(first.status).toEqual({ id: STATUS(2), name: 'In dev', category: 'in-progress' });
    expect(graphql('KanbaiStatusSupport')).toHaveLength(1);
    expect(graphql('KanbaiIssueStatuses')[0]?.variables).toEqual({ fullPath: WEB, iids: ['1'] });
  });

  it('reads no status from a GitLab older than 18.4, which refuses the field', async () => {
    const { client, requests } = gitlab((request) => {
      if (request.url.pathname === `${API}/issues/1`) return restIssue(1);
      if (request.operation === 'KanbaiStatusSupport') {
        return {
          errors: [{ message: "Field 'workItemAllowedStatuses' doesn't exist on type 'Query'" }],
        };
      }
      return undefined;
    });

    const issue = await client.getIssue(WEB, 1);

    expect(issue).not.toHaveProperty('status');
    expect(await client.listNativeStatuses?.(WEB)).toBeNull();
    expect(requests.filter((request) => request.url.pathname === '/api/graphql')).toHaveLength(1);
  });

  it('goes on without statuses when the question fails, and asks again next time', async () => {
    let fail = true;
    const { client, graphql } = gitlab((request) => {
      if (request.url.pathname === `${API}/issues/1`) return restIssue(1);
      if (request.operation === 'KanbaiStatusSupport' && fail) {
        fail = false;
        return Response.json({ message: 'down' }, { status: 500 });
      }
      return premium(request);
    });

    expect(await client.getIssue(WEB, 1)).not.toHaveProperty('status');
    expect((await client.getIssue(WEB, 1)).status?.name).toBe('In dev');
    expect(graphql('KanbaiStatusSupport').length).toBeGreaterThanOrEqual(2);
  });
});

describe('GitLab native statuses of a project', () => {
  it('lists the statuses of the Issue type by category, an unknown category as null', async () => {
    const { client, graphql } = gitlab((request) => premium(request));

    const statuses = await client.listNativeStatuses?.(WEB);
    await client.listNativeStatuses?.(WEB);

    expect(statuses).toEqual([
      { id: STATUS(1), name: 'New', category: 'triage' },
      { id: STATUS(2), name: 'In dev', category: 'in-progress' },
      { id: STATUS(3), name: 'Complete', category: 'done' },
      { id: STATUS(4), name: "Won't do", category: 'canceled' },
      { id: STATUS(5), name: 'Odd', category: null },
    ]);
    // Kept a minute: one read for both.
    expect(graphql('KanbaiNativeStatuses')).toHaveLength(1);
  });

  it('has none on GitLab Free, where the issue type has no status widget', async () => {
    const { client } = gitlab((request) => {
      if (request.url.pathname === `${API}/issues/1`) return restIssue(1);
      return premium(request, { free: true });
    });

    expect(await client.listNativeStatuses?.(WEB)).toBeNull();
    expect((await client.getIssue(WEB, 1)).status).toBeNull();
  });
});

describe('GitLab status writes', () => {
  it('writes the other fields over REST, then the status on the work item, without state_event', async () => {
    const puts: unknown[] = [];
    let mutation: RoutedRequest | undefined;
    const { client } = gitlab((request) => {
      const path = request.url.pathname;
      if (path === '/api/v4/users') return [{ id: 9, username: 'alice' }];
      if (path === `${API}/issues/4` && request.method === 'PUT') {
        puts.push(request.body);
        return restIssue(4);
      }
      if (path === `${API}/issues/4`) return restIssue(4);
      if (request.query.startsWith('mutation KanbaiSetStatus')) {
        mutation = request;
        return { data: { workItemUpdate: { errors: [] } } };
      }
      return premium(request);
    });

    const updated = await client.updateIssue(WEB, 4, {
      state: 'closed',
      assignee: 'alice',
      status: STATUS(2),
    });

    expect(puts).toEqual([{ assignee_ids: [9] }]);
    expect(mutation?.variables).toEqual({ id: 'gid://gitlab/WorkItem/1004', status: STATUS(2) });
    expect(updated.status?.name).toBe('In dev');
  });

  it('reads the work item id when nothing else is written, and reports a refused status', async () => {
    const { client } = gitlab((request) => {
      if (request.url.pathname === `${API}/issues/4`) return restIssue(4);
      if (request.query.startsWith('mutation KanbaiSetStatus')) {
        return { data: { workItemUpdate: { errors: ['Status is not allowed for this type'] } } };
      }
      return premium(request);
    });

    await expect(client.updateIssue(WEB, 4, { status: STATUS(9) })).rejects.toThrow(ForgeError);
    await expect(client.updateIssue(WEB, 4, { status: STATUS(9) })).rejects.toThrow(
      /Status is not allowed for this type/,
    );
  });
});

describe('GitLab status events', () => {
  it('reads the statuses set from the system notes, with the category of that name now', async () => {
    const { client } = gitlab((request) => {
      if (request.url.pathname === `${API}/issues/1/notes`) {
        return [
          restNote(1, 'set status to **New**', true, '2026-11-02T09:00:00Z'),
          restNote(2, 'set status to **in dev**', true, '2026-11-02T10:00:00Z'),
          restNote(3, 'set status to **In dev**', false, '2026-11-02T10:30:00Z'),
          restNote(4, 'added ~"type:bugfix" label', true, '2026-11-02T11:00:00Z'),
          restNote(5, 'set status to **Renamed since**', true, '2026-11-02T12:00:00Z'),
        ];
      }
      return premium(request);
    });

    expect(await client.listStatusEvents?.(WEB, 1)).toEqual([
      { status: 'New', category: 'triage', actor: 'alice', createdAt: '2026-11-02T09:00:00Z' },
      {
        status: 'in dev',
        category: 'in-progress',
        actor: 'alice',
        createdAt: '2026-11-02T10:00:00Z',
      },
      {
        status: 'Renamed since',
        category: null,
        actor: 'alice',
        createdAt: '2026-11-02T12:00:00Z',
      },
    ]);
  });

  it('reads the status and its events in the task bundle on a host with native statuses', async () => {
    const { client, graphql } = gitlab((request) => {
      const path = request.url.pathname;
      if (request.operation === 'KanbaiTask') {
        return {
          data: {
            project: {
              id: 'gid://gitlab/Project/7',
              fullPath: WEB,
              webUrl: `https://gitlab.example.com/${WEB}`,
              repository: { rootRef: 'main', blobs: { nodes: [{ rawBlob: 'version: 1' }] } },
              milestones: page([]),
              issue: {
                iid: '1',
                title: 'Task 1',
                description: '',
                state: 'opened',
                createdAt: AT,
                updatedAt: AT,
                webUrl: `https://gitlab.example.com/${WEB}/-/issues/1`,
                author: { username: 'bob' },
                milestone: null,
                labels: page([]),
                assignees: page([]),
                status: ALLOWED[1],
                notes: page([
                  {
                    id: 'gid://gitlab/Note/1',
                    system: true,
                    author: { username: 'alice' },
                    body: 'set status to **In dev**',
                    createdAt: AT,
                    updatedAt: AT,
                  },
                ]),
              },
            },
          },
        };
      }
      if (path.endsWith('/resource_label_events') || path.endsWith('/resource_state_events')) {
        return [];
      }
      if (path.endsWith('/closed_by') || path.endsWith('/related_merge_requests')) return [];
      return premium(request);
    });

    const bundle = await client.readTaskBundle?.(WEB, 1, {
      rulesFile: '.kanbai.yaml',
      includeLabels: false,
    });

    expect(graphql('KanbaiTask')[0]?.query).toContain('status { id name category }');
    expect(bundle?.issue?.status).toEqual({
      id: STATUS(2),
      name: 'In dev',
      category: 'in-progress',
    });
    expect(bundle?.statusEvents).toEqual([
      { status: 'In dev', category: 'in-progress', actor: 'alice', createdAt: AT },
    ]);
    expect(bundle?.comments).toEqual([]);
  });

  it('asks no status in the bundles of a host without native statuses', async () => {
    const { client, graphql } = gitlab(
      (request) =>
        request.operation === 'KanbaiTask' ? { data: { project: null } } : premium(request),
      { nativeStatuses: false },
    );

    await expect(
      client.readTaskBundle?.(WEB, 1, { rulesFile: '.kanbai.yaml', includeLabels: false }),
    ).rejects.toThrow();
    expect(graphql('KanbaiTask')[0]?.query).not.toContain('status {');
    expect(graphql('KanbaiStatusSupport')).toHaveLength(0);
  });
});
