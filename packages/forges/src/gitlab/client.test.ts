import {
  computeContentChangedAt,
  readContentChangeFacts,
  ForgeAuthError,
  ForgePermissionError,
  ForgeError,
  ForgeNotFoundError,
  ForgeUnknownAssigneeError,
  ForgeRateLimitError,
  deriveTask,
} from '@kanbai/core';
import { describe, expect, it, vi } from 'vitest';
import { fixtureFetch, type Interaction } from '../../test/fixture-fetch.js';
import {
  GITLAB_BASE_URL,
  GITLAB_TEST_TOKEN,
  gitlabClientWith,
  gitlabWorldBody,
} from '../../test/gitlab-world.js';
import { createGitLabClient, projectId } from './client.js';
import { isContentChangeNote } from './system-notes.js';

const NESTED = 'group/sub/web';
const N = '/projects/group%2Fsub%2Fweb';

/** One request and its answer, written compactly. `query` is the exact query string, in order. */
interface Exchange {
  readonly method: 'GET' | 'POST' | 'PUT';
  readonly path: string;
  readonly query?: Readonly<Record<string, string>>;
  readonly body?: unknown;
  readonly status?: number;
  readonly headers?: Readonly<Record<string, string>>;
  readonly response?: unknown;
  readonly text?: string;
  readonly once?: boolean;
}

/** Query of the first page of a paginated list, as the adapter sends it. */
const PAGE_1 = { per_page: '100', page: '1' } as const;

function interaction(exchange: Exchange): Interaction {
  const query = new URLSearchParams(exchange.query).toString();
  return {
    request: {
      method: exchange.method,
      path: query === '' ? exchange.path : `${exchange.path}?${query}`,
      ...('body' in exchange ? { body: exchange.body } : {}),
    },
    response: {
      status: exchange.status ?? 200,
      ...(exchange.headers ? { headers: { ...exchange.headers } } : {}),
      ...(exchange.text === undefined ? { body: exchange.response } : { text: exchange.text }),
    },
    ...(exchange.once ? { once: true } : {}),
  };
}

/** A client served by `exchanges` only, without the contract world. */
function setup(exchanges: readonly Exchange[]) {
  return gitlabClientWith(exchanges.map(interaction), { world: false });
}

/** An issue of the contract world fixture, by iid, to reuse in other exchanges. */
function worldIssue(iid: number): Record<string, unknown> {
  return gitlabWorldBody(`/projects/acme%2Fapi/issues/${String(iid)}`);
}

const user = (id: number, username: string) => ({
  id,
  username,
  name: username,
  avatar_url: null,
});

describe('project ids', () => {
  it('URL-encodes the path of a project in a nested group', async () => {
    expect(projectId(NESTED)).toBe('group%2Fsub%2Fweb');
    const { client, requests } = setup([
      {
        method: 'GET',
        path: N,
        response: {
          path_with_namespace: NESTED,
          default_branch: 'trunk',
          web_url: 'https://gitlab.example.com/group/sub/web',
        },
      },
      {
        method: 'GET',
        path: `${N}/repository/files/docs%2Fsetup.md/raw`,
        query: { ref: 'trunk' },
        text: '# Setup\n',
      },
    ]);

    expect(await client.getRepository(NESTED)).toEqual({
      path: NESTED,
      defaultBranch: 'trunk',
      webUrl: 'https://gitlab.example.com/group/sub/web',
    });
    expect(await client.readFile(NESTED, 'docs/setup.md')).toBe('# Setup\n');
    expect(requests.map((call) => new URL(call.url).pathname)).toContain(
      '/api/v4/projects/group%2Fsub%2Fweb/repository/files/docs%2Fsetup.md/raw',
    );
  });

  it('reads no file in an empty repository, which has no default branch', async () => {
    const { client, requests } = setup([
      {
        method: 'GET',
        path: N,
        response: { path_with_namespace: NESTED, default_branch: null, web_url: 'https://x' },
      },
    ]);
    expect(await client.readFile(NESTED, '.kanbai.yaml')).toBeNull();
    expect(requests).toHaveLength(1);
  });
});

describe('requests', () => {
  it('sends the token as a bearer token, with the KanbAI user agent', async () => {
    const { client, requests } = setup([{ method: 'GET', path: '/user', response: user(1, 'me') }]);
    await client.getCurrentUser();
    const [call] = requests;
    expect(call?.url).toBe(`${GITLAB_BASE_URL}/user`);
    expect(call?.headers.get('authorization')).toBe(`Bearer ${GITLAB_TEST_TOKEN}`);
    expect(call?.headers.get('user-agent')).toBe('KanbAI');
  });

  it('follows x-next-page through every page of open issues', async () => {
    const issue1 = worldIssue(1);
    const issue2 = worldIssue(2);
    const { client, requests } = setup([
      {
        method: 'GET',
        path: `${N}/issues`,
        query: { state: 'opened', ...PAGE_1 },
        headers: { 'x-next-page': '2' },
        response: [issue1],
      },
      {
        method: 'GET',
        path: `${N}/issues`,
        query: { state: 'opened', per_page: '100', page: '2' },
        headers: { 'x-next-page': '' },
        response: [issue2],
      },
    ]);

    const issues = await client.listOpenIssues(NESTED);
    expect(issues.map((issue) => issue.number)).toEqual([1, 2]);
    expect(requests.map((call) => new URL(call.url).searchParams.get('per_page'))).toEqual([
      '100',
      '100',
    ]);
  });
});

describe('issues', () => {
  it('keeps every assignee in API order; the task uses the first one and flags the others', async () => {
    const { client } = setup([
      {
        method: 'GET',
        path: `${N}/issues/1`,
        response: { ...worldIssue(1), assignees: [user(2, 'alice'), user(3, 'bob')] },
      },
    ]);

    const issue = await client.getIssue(NESTED, 1);
    expect(issue.assignees.map((assignee) => assignee.login)).toEqual(['alice', 'bob']);
    const task = deriveTask(issue, ['bugfix']);
    expect(task.assignee?.login).toBe('alice');
    expect(task.anomalies.map((anomaly) => anomaly.code)).toContain('multiple-assignees');
  });

  it('gives the URL under which the browser opens the uploads the issue links to', async () => {
    const { client } = setup([
      { method: 'GET', path: `${N}/issues/1`, response: { ...worldIssue(1), project_id: 31 } },
    ]);

    const issue = await client.getIssue(NESTED, 1);
    expect(issue.uploadsUrl).toBe('https://gitlab.example.com/-/project/31');
  });

  it('resolves an assignee login once, then reuses the id', async () => {
    const issue = worldIssue(2);
    const { client, requests } = setup([
      { method: 'GET', path: '/users', query: { username: 'bob' }, response: [user(3, 'bob')] },
      {
        method: 'PUT',
        path: `${N}/issues/2`,
        body: { assignee_ids: [3] },
        response: { ...issue, assignees: [user(3, 'bob')] },
      },
    ]);

    await client.updateIssue(NESTED, 2, { assignee: 'bob' });
    await client.updateIssue(NESTED, 2, { assignee: 'bob' });
    expect(requests.filter((call) => new URL(call.url).pathname.endsWith('/users'))).toHaveLength(
      1,
    );
  });

  it('resolves an assignee login whatever its case, as GitLab does', async () => {
    const issue = worldIssue(2);
    const { client } = setup([
      { method: 'GET', path: '/users', query: { username: 'Bob' }, response: [user(3, 'bob')] },
      {
        method: 'PUT',
        path: `${N}/issues/2`,
        body: { assignee_ids: [3] },
        response: { ...issue, assignees: [user(3, 'bob')] },
      },
    ]);

    const updated = await client.updateIssue(NESTED, 2, { assignee: 'Bob' });
    expect(updated.assignees.map((assignee) => assignee.login)).toEqual(['bob']);
  });

  it('refuses an unknown assignee login', async () => {
    const { client } = setup([
      { method: 'GET', path: '/users', query: { username: 'ghost' }, response: [] },
    ]);
    const error = await client
      .updateIssue(NESTED, 2, { assignee: 'ghost' })
      .catch((caught: unknown) => caught);
    expect(error).toBeInstanceOf(ForgeUnknownAssigneeError);
    expect(error).toMatchObject({ login: 'ghost', forge: 'gitlab', status: 404 });
  });

  it('closes without any not-planned field, GitLab has none', async () => {
    const { client, requests } = setup([
      {
        method: 'PUT',
        path: `${N}/issues/2`,
        response: { ...worldIssue(2), state: 'closed' },
      },
    ]);
    await client.updateIssue(NESTED, 2, { state: 'closed', closeAsNotPlanned: true });
    expect(requests[0]?.body).toEqual({ state_event: 'close' });
  });

  it('reads the issue back without writing when the update is empty', async () => {
    const { client, requests } = setup([
      { method: 'GET', path: `${N}/issues/2`, response: worldIssue(2) },
    ]);
    expect((await client.updateIssue(NESTED, 2, {})).number).toBe(2);
    expect(requests.map((call) => call.method)).toEqual(['GET']);
  });

  it('sends nothing when there is no label to add or remove', async () => {
    const { client, requests } = setup([]);
    await client.addLabels(NESTED, 2, []);
    await client.removeLabels(NESTED, 2, []);
    expect(requests).toEqual([]);
  });
});

describe('content changes', () => {
  const issue = { ...worldIssue(1), created_at: '2026-11-01T09:00:00.000Z' };
  const note = (body: string, at: string, system = true) => ({
    id: Date.parse(at),
    body,
    author: user(1, 'me'),
    created_at: at,
    updated_at: at,
    system,
  });
  const event = (label: string | null, action: 'add' | 'remove', at: string) => ({
    user: user(1, 'me'),
    created_at: at,
    label: label === null ? null : { name: label },
    action,
  });

  async function changedAt(notes: unknown[], events: unknown[]): Promise<string> {
    const { client } = setup([
      { method: 'GET', path: `${N}/issues/1`, response: issue },
      {
        method: 'GET',
        path: `${N}/issues/1/notes`,
        query: { sort: 'asc', order_by: 'created_at', ...PAGE_1 },
        response: notes,
      },
      {
        method: 'GET',
        path: `${N}/issues/1/resource_label_events`,
        query: PAGE_1,
        response: events,
      },
    ]);
    return computeContentChangedAt(await readContentChangeFacts(client, NESTED, 1));
  }

  it('counts a description edit', async () => {
    expect(await changedAt([note('changed the description', '2026-11-04T09:00:00.000Z')], [])).toBe(
      '2026-11-04T09:00:00.000Z',
    );
  });

  it('ignores comments, other system notes and labels other than sp:*', async () => {
    expect(
      await changedAt(
        [
          note('changed the description', '2026-11-06T09:00:00.000Z', false),
          note('assigned to @bob', '2026-11-06T09:00:00.000Z'),
          note('changed milestone to %"Sprint 2"', '2026-11-06T09:00:00.000Z'),
        ],
        [event('blocked', 'add', '2026-11-06T09:00:00.000Z')],
      ),
    ).toBe('2026-11-01T09:00:00.000Z');
  });

  it('counts an sp:* label removed, and skips events of deleted labels', async () => {
    expect(
      await changedAt(
        [note('changed title from **a** to **b**', '2026-11-02T09:00:00.000Z')],
        [
          event('sp:3', 'remove', '2026-11-03T09:00:00.000Z'),
          event(null, 'add', '2026-11-07T09:00:00.000Z'),
        ],
      ),
    ).toBe('2026-11-03T09:00:00.000Z');
  });

  it('gives the last title or description edit as the text change, sp:* labels left out', async () => {
    const { client } = setup([
      { method: 'GET', path: `${N}/issues/1`, response: issue },
      {
        method: 'GET',
        path: `${N}/issues/1/notes`,
        query: { sort: 'asc', order_by: 'created_at', ...PAGE_1 },
        response: [
          note('changed title from **a** to **b**', '2026-11-02T09:00:00.000Z'),
          note('changed the description', '2026-11-04T09:00:00.000Z'),
          note('changed the description', '2026-11-06T09:00:00.000Z', false),
          note('added ~"sp:3" label', '2026-11-07T09:00:00.000Z'),
        ],
      },
    ]);
    expect(await client.getTextChangedAt(NESTED, 1)).toBe('2026-11-04T09:00:00.000Z');
  });

  it('recognises the GitLab system note wording for title and description edits', () => {
    expect(isContentChangeNote('changed title from **Old** to **New**')).toBe(true);
    expect(isContentChangeNote('changed the description')).toBe(true);
    expect(isContentChangeNote('changed milestone to %"Sprint 2"')).toBe(false);
    expect(isContentChangeNote('added ~"sp:3" label')).toBe(false);
  });

  it('counts a checkbox ticked or unticked, which GitLab records instead of the description note', async () => {
    expect(isContentChangeNote('marked the checklist item **Five attempts** as completed')).toBe(
      true,
    );
    expect(isContentChangeNote('marked the task **Five attempts** as incomplete')).toBe(true);
    expect(
      await changedAt(
        [
          note(
            'marked the checklist item **Five attempts** as completed',
            '2026-11-05T09:00:00.000Z',
          ),
        ],
        [],
      ),
    ).toBe('2026-11-05T09:00:00.000Z');
  });
});

describe('comments and milestones', () => {
  it('refuses a comment id it did not hand out, without a request', async () => {
    const { client, requests } = setup([]);
    await expect(client.updateComment(NESTED, '42', 'x')).rejects.toBeInstanceOf(
      ForgeNotFoundError,
    );
    expect(requests).toEqual([]);
  });

  it('removes a due date and reopens a milestone, looked up by title', async () => {
    const sprint = {
      id: 12,
      title: 'Sprint 2',
      description: null,
      state: 'active',
      start_date: '2026-11-16',
      due_date: null,
    };
    const { client } = setup([
      {
        method: 'GET',
        path: `${N}/milestones`,
        query: { title: 'Sprint 2', ...PAGE_1 },
        response: [sprint],
      },
      {
        method: 'PUT',
        path: `${N}/milestones/12`,
        body: { due_date: null, state_event: 'activate' },
        response: sprint,
      },
    ]);

    const updated = await client.updateMilestone(NESTED, 'Sprint 2', {
      dueDate: null,
      state: 'open',
    });
    expect(updated).toEqual({
      title: 'Sprint 2',
      state: 'open',
      description: '',
      startDate: '2026-11-16',
    });
  });

  const sprint2 = { id: 12, title: 'Sprint 2', description: '', state: 'active' };
  const byTitle = (title: string, response: unknown[], ancestors = false): Exchange => ({
    method: 'GET',
    path: `${N}/milestones`,
    query: { title, ...(ancestors ? { include_ancestors: 'true' } : {}), ...PAGE_1 },
    response,
  });

  it('looks the milestone up by title before attaching an issue to it', async () => {
    const issue = worldIssue(2);
    const { client, requests } = setup([
      byTitle('Sprint 2', [sprint2]),
      {
        method: 'PUT',
        path: `${N}/issues/2`,
        body: { milestone_id: 12 },
        response: { ...issue, milestone: { id: 12, title: 'Sprint 2' } },
      },
    ]);
    const updated = await client.updateIssue(NESTED, 2, { milestone: 'Sprint 2' });
    expect(updated.milestone).toBe('Sprint 2');
    expect(requests.map((call) => call.method)).toEqual(['GET', 'PUT']);
  });

  it('never attaches an issue to a renamed milestone behind an id read earlier', async () => {
    // Sprint 2 (id 12) was listed, then renamed "Sprint 2 (old)"; no milestone is titled Sprint 2.
    const { client, requests } = setup([
      { method: 'GET', path: `${N}/milestones`, query: PAGE_1, response: [sprint2] },
      byTitle('Sprint 2', []),
      byTitle('Sprint 2', [], true),
    ]);
    await client.listMilestones(NESTED);
    const error = await client
      .updateIssue(NESTED, 2, { milestone: 'Sprint 2' })
      .catch((caught: unknown) => caught);
    expect(error).toBeInstanceOf(ForgeNotFoundError);
    expect(requests.filter((call) => call.method === 'PUT')).toEqual([]);
  });

  it('updates the milestone that has the title now, not a renamed one', async () => {
    // Sprint 2 (id 12) was renamed, and a new Sprint 2 (id 15) created after the list.
    const recreated = { ...sprint2, id: 15 };
    const { client, requests } = setup([
      { method: 'GET', path: `${N}/milestones`, query: PAGE_1, response: [sprint2] },
      byTitle('Sprint 2', [recreated]),
      { method: 'PUT', path: `${N}/milestones/15`, response: { ...recreated, state: 'closed' } },
    ]);

    await client.listMilestones(NESTED);
    const updated = await client.updateMilestone(NESTED, 'Sprint 2', { state: 'closed' });
    expect(updated.state).toBe('closed');
    expect(
      requests.filter((call) => call.method === 'PUT').map((call) => new URL(call.url).pathname),
    ).toEqual([`/api/v4${N}/milestones/15`]);
  });

  it('fails when GitLab does not set the milestone it was given', async () => {
    const issue = worldIssue(2);
    const { client } = setup([
      byTitle('Sprint 2', [sprint2]),
      // GitLab ignores an unknown milestone_id (deleted since) and answers 200 without milestone.
      { method: 'PUT', path: `${N}/issues/2`, body: { milestone_id: 12 }, response: issue },
    ]);
    const error = await client
      .updateIssue(NESTED, 2, { milestone: 'Sprint 2' })
      .catch((caught: unknown) => caught);
    expect(error).toBeInstanceOf(ForgeError);
    expect(error).not.toBeInstanceOf(ForgeNotFoundError);
  });

  describe('group milestones', () => {
    const groupSprint = { ...sprint2, id: 40 };

    it('refuses to attach an issue to a milestone of a parent group, and says so', async () => {
      const { client, requests } = setup([
        byTitle('Sprint 2', []),
        byTitle('Sprint 2', [groupSprint], true),
      ]);
      const error = await client
        .updateIssue(NESTED, 2, { milestone: 'Sprint 2' })
        .catch((caught: unknown) => caught);
      expect(error).toBeInstanceOf(ForgeNotFoundError);
      expect((error as Error).message).toContain('belongs to a parent group');
      expect(requests.filter((call) => call.method === 'PUT')).toEqual([]);
    });

    it('refuses to update a milestone of a parent group', async () => {
      const { client, requests } = setup([
        byTitle('Sprint 2', []),
        byTitle('Sprint 2', [groupSprint], true),
      ]);
      await expect(client.updateMilestone(NESTED, 'Sprint 2', { state: 'closed' })).rejects.toThrow(
        'belongs to a parent group',
      );
      expect(requests.filter((call) => call.method === 'PUT')).toEqual([]);
    });

    it("lists only the issues of the project's milestone with that title", async () => {
      const issue = worldIssue(2);
      const { client } = setup([
        {
          method: 'GET',
          path: `${N}/issues`,
          query: { state: 'all', milestone: 'Sprint 2', ...PAGE_1 },
          response: [
            { ...issue, iid: 2, milestone: { id: 12, title: 'Sprint 2' } },
            { ...issue, iid: 3, milestone: { id: 40, title: 'Sprint 2', group_id: 9 } },
          ],
        },
      ]);
      const issues = await client.listIssuesByMilestone(NESTED, 'Sprint 2');
      expect(issues.map((listed) => listed.number)).toEqual([2]);
    });
  });
});

describe('errors', () => {
  const failing = (status: number, headers: Record<string, string> = {}) =>
    setup([{ method: 'GET', path: '/user', status, headers, response: { message: 'nope' } }])
      .client;

  it('maps 401 to ForgeAuthError, 403 to ForgePermissionError, 404 to ForgeNotFoundError', async () => {
    const unauthorized = await failing(401)
      .getCurrentUser()
      .catch((error: unknown) => error);
    expect(unauthorized).toBeInstanceOf(ForgeAuthError);
    expect(unauthorized).toMatchObject({
      forge: 'gitlab',
      host: 'gitlab.example.com',
      status: 401,
    });
    expect((unauthorized as Error).message).toContain(
      'glab auth login --hostname gitlab.example.com',
    );
    expect((unauthorized as Error).message).not.toContain(GITLAB_TEST_TOKEN);

    const forbidden = await failing(403)
      .getCurrentUser()
      .catch((error: unknown) => error);
    expect(forbidden).toBeInstanceOf(ForgePermissionError);
    expect(forbidden).not.toBeInstanceOf(ForgeAuthError);
    expect(forbidden).toMatchObject({ forge: 'gitlab', host: 'gitlab.example.com', status: 403 });
    expect((forbidden as Error).message).toContain('permission');
    expect((forbidden as Error).message).not.toContain('glab auth login');
    await expect(failing(404).getCurrentUser()).rejects.toBeInstanceOf(ForgeNotFoundError);
  });

  it('maps 429 to ForgeRateLimitError with the RateLimit-Reset time', async () => {
    const error = await failing(429, { 'RateLimit-Reset': '1795900000' })
      .getCurrentUser()
      .catch((caught: unknown) => caught);
    expect(error).toBeInstanceOf(ForgeRateLimitError);
    expect((error as ForgeRateLimitError).resetAt).toBe(new Date(1795900000 * 1000).toISOString());
  });

  it('falls back to Retry-After, counted from now, when RateLimit-Reset is missing', async () => {
    vi.useFakeTimers({ now: new Date('2026-11-28T10:00:00.000Z') });
    try {
      const error = await failing(429, { 'Retry-After': '60' })
        .getCurrentUser()
        .catch((caught: unknown) => caught);
      expect((error as ForgeRateLimitError).resetAt).toBe('2026-11-28T10:01:00.000Z');
    } finally {
      vi.useRealTimers();
    }
  });

  it('maps a rate limit without reset header to a null reset time', async () => {
    const error = await failing(429)
      .getCurrentUser()
      .catch((caught: unknown) => caught);
    expect((error as ForgeRateLimitError).resetAt).toBeNull();
  });

  it('maps other statuses, network failures and unexpected bodies to ForgeError', async () => {
    const server = await failing(500)
      .getCurrentUser()
      .catch((caught: unknown) => caught);
    expect(server).toBeInstanceOf(ForgeError);
    expect(server).not.toBeInstanceOf(ForgeNotFoundError);
    expect((server as ForgeError).status).toBe(500);

    const offline = createGitLabClient({
      host: 'gitlab.example.com',
      getToken: () => Promise.resolve('test-token'),
      fetch: () => Promise.reject(new TypeError('fetch failed')),
    });
    const network = await offline.getCurrentUser().catch((caught: unknown) => caught);
    expect(network).toBeInstanceOf(ForgeError);
    expect((network as ForgeError).status).toBeNull();

    const odd = setup([{ method: 'GET', path: '/user', response: { id: 'one' } }]).client;
    await expect(odd.getCurrentUser()).rejects.toBeInstanceOf(ForgeError);
  });
});

describe('retries', () => {
  const NOTES = '/projects/acme%2Fapi/issues/1/notes';
  const note = {
    id: 501,
    body: 'Sprint started.',
    system: false,
    author: user(1, 'alice'),
    created_at: '2026-11-28T10:00:00.000Z',
    updated_at: '2026-11-28T10:00:00.000Z',
  };
  const sprint = {
    id: 12,
    title: 'Sprint 2',
    description: null,
    state: 'active',
    start_date: '2026-11-16',
    due_date: '2026-11-27',
  };

  it('retries a GET answered 503, after a backoff', async () => {
    const { client, requests, waits } = setup([
      { method: 'GET', path: '/user', status: 503, response: { message: 'down' }, once: true },
      { method: 'GET', path: '/user', response: user(1, 'alice') },
    ]);
    expect((await client.getCurrentUser()).login).toBe('alice');
    expect(requests).toHaveLength(2);
    expect(waits).toEqual([1000]);
  });

  it('retries a PUT answered 502, since sending it again changes nothing more', async () => {
    const { client, requests } = setup([
      {
        method: 'GET',
        path: `${N}/milestones`,
        query: { title: 'Sprint 2', ...PAGE_1 },
        response: [sprint],
      },
      {
        method: 'PUT',
        path: `${N}/milestones/12`,
        status: 502,
        response: { message: 'Bad Gateway' },
        once: true,
      },
      { method: 'PUT', path: `${N}/milestones/12`, response: { ...sprint, state: 'closed' } },
    ]);
    const updated = await client.updateMilestone(NESTED, 'Sprint 2', { state: 'closed' });
    expect(updated.state).toBe('closed');
    expect(requests.map((request) => request.method)).toEqual(['GET', 'PUT', 'PUT']);
  });

  it('retries a POST refused with 429, waiting the Retry-After it gives', async () => {
    const { client, requests, waits } = setup([
      {
        method: 'POST',
        path: NOTES,
        status: 429,
        headers: { 'Retry-After': '3' },
        response: { message: 'Retry later' },
        once: true,
      },
      { method: 'POST', path: NOTES, status: 201, response: note },
    ]);
    await client.createComment('acme/api', 1, 'Sprint started.');
    expect(requests.map((request) => request.method)).toEqual(['POST', 'POST']);
    expect(waits).toHaveLength(1);
    expect(waits[0]).toBeGreaterThan(2000);
    expect(waits[0]).toBeLessThanOrEqual(3000);
  });

  it('never sends a POST again after a 502: GitLab may have created the note', async () => {
    const { client, requests, waits } = setup([
      {
        method: 'POST',
        path: NOTES,
        status: 502,
        response: { message: 'Bad Gateway' },
        once: true,
      },
      { method: 'POST', path: NOTES, status: 201, response: note },
    ]);
    await expect(client.createComment('acme/api', 1, 'x')).rejects.toMatchObject({ status: 502 });
    expect(requests).toHaveLength(1);
    expect(waits).toEqual([]);
  });

  it('gives up after three attempts', async () => {
    const { client, requests, waits } = setup([
      { method: 'GET', path: '/user', status: 503, response: { message: 'down' } },
    ]);
    await expect(client.getCurrentUser()).rejects.toMatchObject({ status: 503 });
    expect(requests).toHaveLength(3);
    expect(waits).toEqual([1000, 2000]);
  });
});

describe('approvals and assignees', () => {
  const ISSUE = '/projects/acme%2Fapi/issues/1';
  const user = (id: number, username: string) => ({ id, username, name: null, avatar_url: null });
  const emoji = (id: number, userId: number, username: string) => ({
    id,
    name: 'thumbsup',
    user: user(userId, username),
    created_at: '2026-11-06T09:00:00.000Z',
  });
  const emojis = (body: unknown[]): Interaction => ({
    request: { method: 'GET', path: `${ISSUE}/award_emoji?per_page=100&page=1` },
    response: { status: 200, headers: { 'x-next-page': '' }, body },
  });

  it("awards the current user's 👍 once", async () => {
    const award: Interaction = {
      request: { method: 'POST', path: `${ISSUE}/award_emoji`, body: { name: 'thumbsup' } },
      response: { status: 201, body: emoji(700, 1, 'me') },
    };
    const first = gitlabClientWith([emojis([emoji(601, 2, 'alice')]), award]);
    await first.client.addApproval('acme/api', 1);
    expect(first.requests.some((request) => request.method === 'POST')).toBe(true);

    const again = gitlabClientWith([emojis([emoji(700, 1, 'me')]), award]);
    await again.client.addApproval('acme/api', 1);
    expect(again.requests.some((request) => request.method === 'POST')).toBe(false);
  });

  it("removes only the current user's 👍", async () => {
    const { client, requests } = gitlabClientWith([
      emojis([emoji(601, 2, 'alice'), emoji(700, 1, 'me')]),
      {
        request: { method: 'DELETE', path: `${ISSUE}/award_emoji/700` },
        response: { status: 204 },
      },
    ]);
    await client.removeApproval('acme/api', 1);
    expect(requests.filter((request) => request.method === 'DELETE').map((r) => r.url)).toEqual([
      `${GITLAB_BASE_URL}${ISSUE}/award_emoji/700`,
    ]);
  });

  it('lists the users of the project, sorted by login', async () => {
    const { client } = gitlabClientWith([
      {
        request: { method: 'GET', path: '/projects/acme%2Fapi/users?per_page=100&page=1' },
        response: {
          status: 200,
          headers: { 'x-next-page': '' },
          body: [user(3, 'zoe'), user(2, 'alice')],
        },
      },
    ]);
    expect((await client.listAssignableUsers('acme/api')).map((u) => u.login)).toEqual([
      'alice',
      'zoe',
    ]);
  });
});

describe('open merge requests', () => {
  const P = '/projects/acme%2Fapi';
  const mergeRequest = (iid: number) => ({
    iid,
    title: `Merge request ${String(iid)}`,
    web_url: `https://gitlab.example.com/acme/api/-/merge_requests/${String(iid)}`,
    draft: false,
    author: user(3, 'bob'),
    created_at: '2026-11-06T09:00:00.000Z',
    updated_at: '2026-11-06T09:00:00.000Z',
  });
  const approvals = (
    iid: number,
    response: { approved: boolean; approvals_required: number; approvers: string[] },
  ): Exchange => ({
    method: 'GET',
    path: `${P}/merge_requests/${String(iid)}/approvals`,
    response: {
      approved: response.approved,
      approvals_required: response.approvals_required,
      approvals_left: 0,
      approved_by: response.approvers.map((username, index) => ({
        user: user(10 + index, username),
      })),
    },
  });

  it('follows the approval rules of a paid tier, and needs one approval without rules', async () => {
    const { client } = setup([
      {
        method: 'GET',
        path: `${P}/merge_requests`,
        query: { state: 'opened', order_by: 'created_at', sort: 'asc', ...PAGE_1 },
        response: [1, 2, 3, 4, 5].map(mergeRequest),
      },
      // Premium: a rule asks for 2 approvals, 1 given.
      approvals(1, { approved: false, approvals_required: 2, approvers: ['alice'] }),
      // Premium: the rules are met.
      approvals(2, { approved: true, approvals_required: 2, approvers: ['carol', 'alice'] }),
      // No rule (a paid tier without rules may say approved with nobody's approval).
      approvals(3, { approved: true, approvals_required: 0, approvers: [] }),
      // Free: one approval.
      approvals(4, { approved: true, approvals_required: 0, approvers: ['alice'] }),
      // Free: none.
      approvals(5, { approved: false, approvals_required: 0, approvers: [] }),
    ]);

    const requests = await client.listOpenChangeRequests('acme/api');

    expect(
      requests.map((request) => [request.number, request.approved, request.approvedBy]),
    ).toEqual([
      [1, false, ['alice']],
      [2, true, ['alice', 'carol']],
      [3, false, []],
      [4, true, ['alice']],
      [5, false, []],
    ]);
  });

  it('reads at most 4 approvals at a time on one host, every repository included', async () => {
    const list = (path: string): Exchange => ({
      method: 'GET',
      path: `/projects/${encodeURIComponent(path)}/merge_requests`,
      query: { state: 'opened', order_by: 'created_at', sort: 'asc', ...PAGE_1 },
      response: [1, 2, 3, 4, 5].map(mergeRequest),
    });
    const approvalsOf = (path: string, iid: number): Exchange => ({
      method: 'GET',
      path: `/projects/${encodeURIComponent(path)}/merge_requests/${String(iid)}/approvals`,
      response: { approved: false, approvals_required: 0, approved_by: [] },
    });
    const paths = ['acme/api', 'acme/web', 'acme/docs'];
    const mock = fixtureFetch(
      paths
        .flatMap((path) => [list(path), ...[1, 2, 3, 4, 5].map((iid) => approvalsOf(path, iid))])
        .map(interaction),
      GITLAB_BASE_URL,
    );
    let running = 0;
    let most = 0;
    const client = createGitLabClient({
      host: 'gitlab.example.com',
      getToken: () => Promise.resolve(GITLAB_TEST_TOKEN),
      fetch: async (input, init) => {
        const approvals = input.includes('/approvals');
        if (approvals) most = Math.max(most, ++running);
        await new Promise((resolve) => setTimeout(resolve, 5));
        if (approvals) running -= 1;
        return mock.fetch(input, init);
      },
    });

    const lists = await Promise.all(paths.map((path) => client.listOpenChangeRequests(path)));

    expect(lists.map((requests) => requests.length)).toEqual([5, 5, 5]);
    expect(most).toBe(4);
  });
});

describe('linked merge requests', () => {
  const request = (iid: number, title: string, state: string) => ({
    iid,
    title,
    state,
    web_url: `https://gitlab.example.com/acme/api/-/merge_requests/${String(iid)}`,
    references: { full: `acme/api!${String(iid)}` },
  });
  const list = (endpoint: string, body: unknown[]) => ({
    request: {
      method: 'GET' as const,
      path: `/projects/acme%2Fapi/issues/1/${endpoint}?per_page=100&page=1`,
    },
    response: { status: 200, headers: { 'x-next-page': '' }, body },
  });

  it('lists the closing ones first, then those that only mention the issue, each once', async () => {
    // !12 targets a branch other than the default one with `Refs #1`: only related. !10 closes
    // the issue but GitLab does not list it as related.
    const { client } = gitlabClientWith([
      list('closed_by', [request(10, 'Fix the login', 'opened')]),
      list('related_merge_requests', [
        request(11, 'Log the login errors', 'merged'),
        request(12, 'Switch the profiles', 'opened'),
        request(13, 'Old try', 'closed'),
      ]),
    ]);

    expect(await client.getLinkedChangeRequests('acme/api', 1)).toEqual([
      {
        url: 'https://gitlab.example.com/acme/api/-/merge_requests/10',
        path: 'acme/api',
        number: 10,
        title: 'Fix the login',
        merged: false,
        closes: true,
      },
      {
        url: 'https://gitlab.example.com/acme/api/-/merge_requests/11',
        path: 'acme/api',
        number: 11,
        title: 'Log the login errors',
        merged: true,
        closes: false,
      },
      {
        url: 'https://gitlab.example.com/acme/api/-/merge_requests/12',
        path: 'acme/api',
        number: 12,
        title: 'Switch the profiles',
        merged: false,
        closes: false,
      },
    ]);
  });

  const fromWeb = (iid: number, title: string, state: string) => ({
    ...request(iid, title, state),
    web_url: `https://gitlab.example.com/acme/front/web/-/merge_requests/${String(iid)}`,
    references: { full: `acme/front/web!${String(iid)}` },
  });
  const closesIssues = (iid: number, issues: unknown[]) => ({
    request: {
      method: 'GET' as const,
      path: `/projects/acme%2Ffront%2Fweb/merge_requests/${String(iid)}/closes_issues?per_page=100&page=1`,
    },
    response: {
      status: 200,
      headers: { 'x-next-page': '' },
      body: issues.map((issue) =>
        typeof issue === 'string' ? { references: { full: issue } } : issue,
      ),
    },
  });

  it('gives the project of a merge request from another project that only mentions the issue', async () => {
    const { client } = gitlabClientWith([
      list('closed_by', []),
      list('related_merge_requests', [fromWeb(7, 'Use the new login', 'opened')]),
      closesIssues(7, [{ id: 'PROJ-123', title: 'PROJ-123' }, 'acme/front/web#3']),
    ]);

    expect(await client.getLinkedChangeRequests('acme/api', 1)).toEqual([
      expect.objectContaining({ path: 'acme/front/web', number: 7, closes: false }),
    ]);
  });

  it('marks as closing a merge request from another project that closes the issue', async () => {
    // `closed_by` only lists the issue's own project: !7 says `Closes acme/api#1` from
    // acme/front/web, so GitLab lists it as related only, and its `closes_issues` names the issue.
    // !8 is closed without merge: it is left out, and nobody asks it.
    const { client } = gitlabClientWith([
      list('closed_by', [request(10, 'Fix the login', 'opened')]),
      list('related_merge_requests', [
        request(10, 'Fix the login', 'opened'),
        fromWeb(7, 'Use the new login', 'opened'),
        fromWeb(8, 'Old try', 'closed'),
      ]),
      // A Jira issue comes without `references`.
      closesIssues(7, [{ id: 'PROJ-123', title: 'PROJ-123' }, 'acme/front/web#3', 'ACME/api#1']),
    ]);

    expect(await client.getLinkedChangeRequests('acme/api', 1)).toEqual([
      expect.objectContaining({ path: 'acme/api', number: 10, closes: true }),
      expect.objectContaining({ path: 'acme/front/web', number: 7, closes: true }),
    ]);
  });
});

describe('linked merge requests of other projects', () => {
  it('asks at most 4 of them at a time which issues they close', async () => {
    const iids = [1, 2, 3, 4, 5, 6];
    const related = iids.map((iid) => ({
      iid,
      title: `Change ${String(iid)}`,
      state: 'opened',
      web_url: `https://gitlab.example.com/acme/web/-/merge_requests/${String(iid)}`,
      references: { full: `acme/web!${String(iid)}` },
    }));
    const mock = fixtureFetch(
      (
        [
          {
            method: 'GET',
            path: '/projects/acme%2Fapi/issues/1/closed_by',
            query: PAGE_1,
            response: [],
          },
          {
            method: 'GET',
            path: '/projects/acme%2Fapi/issues/1/related_merge_requests',
            query: PAGE_1,
            response: related,
          },
          ...iids.map((iid): Exchange => ({
            method: 'GET',
            path: `/projects/acme%2Fweb/merge_requests/${String(iid)}/closes_issues`,
            query: PAGE_1,
            response: iid === 6 ? [{ references: { full: 'acme/api#1' } }] : [],
          })),
        ] satisfies Exchange[]
      ).map(interaction),
      GITLAB_BASE_URL,
    );
    let running = 0;
    let most = 0;
    const client = createGitLabClient({
      host: 'gitlab.example.com',
      getToken: () => Promise.resolve(GITLAB_TEST_TOKEN),
      fetch: async (input, init) => {
        const closes = input.includes('/closes_issues');
        if (closes) most = Math.max(most, ++running);
        await new Promise((resolve) => setTimeout(resolve, 5));
        if (closes) running -= 1;
        return mock.fetch(input, init);
      },
    });

    const requests = await client.getLinkedChangeRequests('acme/api', 1);

    expect(requests.map(({ number, closes }) => [number, closes])).toEqual([
      [6, true],
      [1, false],
      [2, false],
      [3, false],
      [4, false],
      [5, false],
    ]);
    expect(most).toBe(4);
  });
});

describe('uploads', () => {
  function uploadClient(response: Response) {
    const sent: { url: string; init: RequestInit }[] = [];
    const client = createGitLabClient({
      host: 'gitlab.example.com',
      getToken: () => Promise.resolve(GITLAB_TEST_TOKEN),
      fetch: (url, init) => {
        sent.push({ url, init });
        return Promise.resolve(response);
      },
    });
    return { client, sent };
  }

  it('posts the file as multipart form data to the project uploads, and links it where the browser opens it', async () => {
    const { client, sent } = uploadClient(
      Response.json(
        {
          id: 42,
          alt: 'design notes.pdf',
          url: '/uploads/0123abcd/design%20notes.pdf',
          full_path: '/-/project/7/uploads/0123abcd/design%20notes.pdf',
          markdown: '[design notes.pdf](/uploads/0123abcd/design%20notes.pdf)',
        },
        { status: 201 },
      ),
    );
    const upload = await client.uploadFile(NESTED, {
      name: 'design notes.pdf',
      content: new TextEncoder().encode('%PDF'),
      contentType: 'application/pdf',
    });

    expect(upload).toEqual({
      name: 'design notes.pdf',
      // The project-path URL (`/group/sub/web/uploads/…`) answers 404 for new uploads.
      url: 'https://gitlab.example.com/-/project/7/uploads/0123abcd/design%20notes.pdf',
      uploadsUrl: 'https://gitlab.example.com/-/project/7',
      markdown: '[design notes.pdf](/uploads/0123abcd/design%20notes.pdf)',
    });
    const [request] = sent;
    expect(request?.url).toBe(`${GITLAB_BASE_URL}${N}/uploads`);
    expect(request?.init.method).toBe('POST');
    const headers = new Headers(request?.init.headers);
    expect(headers.get('authorization')).toBe(`Bearer ${GITLAB_TEST_TOKEN}`);
    // `fetch` sets the multipart type with its boundary.
    expect(headers.get('content-type')).toBeNull();
    const form = request?.init.body;
    expect(form).toBeInstanceOf(FormData);
    const file = (form as FormData).get('file');
    expect(file).toBeInstanceOf(File);
    expect((file as File).name).toBe('design notes.pdf');
    expect((file as File).type).toBe('application/pdf');
    expect(await (file as File).text()).toBe('%PDF');
  });

  it('reports a file GitLab refuses as a ForgeError with its message', async () => {
    const { client } = uploadClient(
      Response.json({ message: 'File is too big (12MB). Max filesize: 10MB.' }, { status: 413 }),
    );
    const error = await client
      .uploadFile(NESTED, { name: 'big.zip', content: new Uint8Array(3) })
      .catch((failure: unknown) => failure);
    expect(error).toBeInstanceOf(ForgeError);
    expect((error as ForgeError).status).toBe(413);
    expect((error as ForgeError).message).toContain('Max filesize: 10MB');
  });
});
