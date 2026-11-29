import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '../router.js';
import { fakeApi, type FakeRoutes } from '../testing/fake-api.js';
import BacklogView from './BacklogView.vue';

const API = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
const WEB = { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/sub/web' } as const;
const BARE = { forge: 'github', host: 'github.com', path: 'acme/bare' } as const;

const API_RULES = {
  version: 1,
  types: {
    bugfix: { approvals: 2, storyPoints: 'required' },
    documentation: { approvals: 1, storyPoints: 'optional' },
  },
};
const WEB_RULES = { version: 1, types: { migration: { approvals: 0, storyPoints: 'optional' } } };

const REPOS = {
  repos: [
    { repo: API, rules: { status: 'ok', rules: API_RULES } },
    { repo: WEB, rules: { status: 'ok', rules: WEB_RULES } },
    {
      repo: BARE,
      rules: {
        status: 'missing-rules',
        file: '.kanbai.yaml',
        defaultBranch: 'main',
        defaultRules: 'version: 1\n',
      },
    },
  ],
};

const alice = { login: 'alice', name: 'Alice Martin', avatarUrl: 'https://avatars.example/alice' };

function task(overrides: Record<string, unknown> = {}) {
  const repo = (overrides.repo as typeof API | undefined) ?? API;
  const number = (overrides.number as number | undefined) ?? 12;
  return {
    ref: `${repo.path}#${String(number)}`,
    repo,
    number,
    title: 'Fix the login',
    url: `https://${repo.host}/${repo.path}/issues/${String(number)}`,
    createdAt: '2026-11-01T09:00:00Z',
    updatedAt: '2026-11-03T10:00:00Z',
    status: 'todo',
    blocked: false,
    type: 'bugfix',
    priority: 'normal',
    estimate: 3,
    assignee: null,
    milestone: null,
    ready: false,
    readyReasons: [],
    approvals: { valid: 1, stale: 0, required: 2 },
    anomalies: [],
    ...overrides,
  };
}

const ITEMS = [
  task({
    number: 12,
    title: 'Fix the login',
    priority: 'critical',
    status: 'in-progress',
    assignee: alice,
    ready: true,
    approvals: { valid: 2, stale: 1, required: 2 },
  }),
  task({
    repo: WEB,
    number: 7,
    title: 'Move to Postgres',
    type: null,
    estimate: null,
    blocked: true,
    approvals: { valid: 0, stale: 0, required: null },
    anomalies: [
      { code: 'missing-type', message: 'The issue has no type:* label.' },
      { code: 'missing-dod', message: 'The issue body has no Definition of Done section.' },
    ],
  }),
];

interface Options {
  items?: unknown[];
  warnings?: unknown[];
  routes?: FakeRoutes;
}

async function mountView(path = '/backlog', options: Options = {}) {
  const backlogUrls: URL[] = [];
  const bodies: { key: string; body: unknown }[] = [];
  /** Records the JSON body of a write before answering it. */
  const record = (key: string, answer: FakeRoutes[string]) => async (request: Request) => {
    bodies.push({ key, body: await request.clone().json() });
    return answer(request);
  };
  const api = fakeApi({
    'GET /api/repos': () => Response.json(REPOS),
    'GET /api/backlog': (request) => {
      backlogUrls.push(new URL(request.url));
      return Response.json({ items: options.items ?? ITEMS, warnings: options.warnings ?? [] });
    },
    ...Object.fromEntries(
      Object.entries(options.routes ?? {}).map(([key, answer]) => [
        key,
        key.startsWith('GET ') ? answer : record(key, answer),
      ]),
    ),
  });
  const router = createAppRouter(createMemoryHistory());
  await router.push(path);
  const wrapper = mount(BacklogView, {
    global: { plugins: [router], provide: api.provide },
    attachTo: document.body,
  });
  await flushPromises();
  return { wrapper, router, api, backlogUrls, bodies };
}

type Wrapper = Awaited<ReturnType<typeof mountView>>['wrapper'];

const row = (wrapper: Wrapper, ref: string) =>
  wrapper.get(`[data-testid="backlog-row"][data-ref="${ref}"]`);
const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]');
const inDialog = <E extends HTMLElement = HTMLElement>(testId: string) =>
  dialog()?.querySelector<E>(`[data-testid="${testId}"]`) ?? null;

function setValue(element: HTMLInputElement | HTMLSelectElement | null, value: string): void {
  if (element === null) throw new Error('No such field.');
  element.value = value;
  element.dispatchEvent(new Event(element instanceof HTMLSelectElement ? 'change' : 'input'));
}

const params = (url: URL | undefined) =>
  url === undefined ? [] : [...url.searchParams.entries()].map(([k, v]) => `${k}=${v}`);

const created = () =>
  Response.json(
    { task: task({ number: 13, title: 'Add a rate limit' }), warnings: [] },
    { status: 201 },
  );
const refusal = (code: string, message: string, status = 422) =>
  Response.json({ error: { code, message, details: {} } }, { status });

describe('BacklogView', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  it('renders each task with its pills, badges, estimate, assignee and approvals', async () => {
    const { wrapper } = await mountView();

    const rows = wrapper.findAll('[data-testid="backlog-row"]');
    expect(rows.map((r) => r.attributes('data-ref'))).toEqual(['acme/api#12', 'group/sub/web#7']);
    expect(wrapper.get('[data-testid="backlog-count"]').text()).toBe('2 tasks');

    const login = row(wrapper, 'acme/api#12');
    expect(login.get('[data-testid="row-priority"]').text()).toBe('Critical');
    expect(login.get('[data-testid="row-priority"]').attributes('data-tone')).toBe('danger');
    expect(login.get('[data-testid="row-repo"]').text()).toBe('github.com/acme/api');
    expect(login.get('[data-testid="row-number"]').text()).toBe('#12');
    expect(login.get('[data-testid="row-title"]').text()).toBe('Fix the login');
    expect(login.get('[data-testid="row-title"]').attributes('href')).toBe('/tasks/acme/api%2312');
    expect(login.get('[data-testid="row-type"]').text()).toBe('bugfix');
    expect(login.get('[data-testid="row-estimate"]').text()).toBe('3 pts');
    expect(login.get('[data-testid="row-assignee"] [role="img"]').attributes('aria-label')).toBe(
      'Alice Martin (alice)',
    );
    expect(login.get('[data-testid="row-status"]').text()).toBe('In progress');
    expect(login.get('[data-testid="badge-ready"]').text()).toBe('Ready');
    expect(login.find('[data-testid="badge-blocked"]').exists()).toBe(false);
    expect(login.find('[data-testid="badge-attention"]').exists()).toBe(false);
    expect(login.get('[data-testid="row-approvals"]').text()).toBe('👍 2/2');
    expect(login.get('[data-testid="row-approvals"]').attributes('title')).toBe(
      '2 approvals (2 required), 1 given before the last change no longer count',
    );

    const postgres = row(wrapper, 'group/sub/web#7');
    expect(postgres.get('[data-testid="row-priority"]').text()).toBe('Normal');
    expect(postgres.get('[data-testid="row-repo"]').text()).toBe(
      'gitlab.example.com/group/sub/web',
    );
    expect(postgres.get('[data-testid="row-type"]').text()).toBe('No type');
    expect(postgres.get('[data-testid="row-estimate"]').text()).toBe('-');
    expect(postgres.find('[data-testid="row-assignee"] [role="img"]').exists()).toBe(false);
    expect(postgres.get('[data-testid="row-status"]').text()).toBe('To do');
    expect(postgres.find('[data-testid="badge-ready"]').exists()).toBe(false);
    expect(postgres.get('[data-testid="badge-blocked"]').text()).toBe('Blocked');
    const attention = postgres.get('[data-testid="badge-attention"]');
    expect(attention.text()).toBe('Needs attention');
    expect(attention.attributes('title')).toBe(
      'The issue has no type:* label.\nThe issue body has no Definition of Done section.',
    );
    expect(postgres.get('[data-testid="row-approvals"]').text()).toBe('👍 0/-');
  });

  it.each([
    ['repo', 'gitlab.example.com/group/sub/web', 'repo=gitlab.example.com/group/sub/web'],
    ['type', 'migration', 'type=migration'],
    ['type', '', 'type='],
    ['priority', 'high', 'priority=high'],
    ['status', 'in-progress', 'status=in-progress'],
    ['assignee', 'alice', 'assignee=alice'],
    ['assignee', '', 'assignee='],
    ['ready', 'true', 'ready=true'],
    ['blocked', 'false', 'blocked=false'],
    ['anomalies', 'true', 'anomalies=true'],
  ])('filter %s=%s updates the URL query and the request', async (key, value, param) => {
    const { wrapper, router, backlogUrls } = await mountView();
    expect(params(backlogUrls.at(-1))).toEqual([]);

    await wrapper.get(`[data-testid="filter-${key}"] summary`).trigger('click');
    await wrapper.get(`[data-testid="filter-option-${key}"][data-value="${value}"]`).setValue(true);
    await flushPromises();

    expect(router.currentRoute.value.query).toEqual({ [key]: [value] });
    expect(params(backlogUrls.at(-1))).toEqual([param]);
    expect(backlogUrls).toHaveLength(2);
  });

  it('combines filters, reads them from the URL and clears them', async () => {
    const { wrapper, router, backlogUrls } = await mountView(
      '/backlog?priority=critical&priority=high&assignee=&status=urgent',
    );

    // `urgent` is not a status: dropped rather than refused by the API.
    expect(params(backlogUrls[0])).toEqual(['priority=critical', 'priority=high', 'assignee=']);
    expect(wrapper.get('[data-testid="filter-count-priority"]').text()).toBe('2 selected');
    expect(wrapper.get('[data-testid="filter-toggle-assignee"]').text()).toBe(
      'Assignee: Unassigned',
    );

    await wrapper.get('[data-testid="filter-option-priority"][data-value="high"]').setValue(false);
    await flushPromises();
    expect(router.currentRoute.value.query).toEqual({ priority: ['critical'], assignee: [''] });
    expect(params(backlogUrls.at(-1))).toEqual(['priority=critical', 'assignee=']);

    await wrapper.get('[data-testid="filters-clear"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.query).toEqual({});
    expect(params(backlogUrls.at(-1))).toEqual([]);
  });

  it('offers the types of every repository and the assignees seen', async () => {
    const { wrapper } = await mountView();

    const values = (key: string) =>
      wrapper
        .findAll(`[data-testid="filter-option-${key}"]`)
        .map((option) => option.attributes('data-value'));
    expect(values('repo')).toEqual([
      'github.com/acme/api',
      'gitlab.example.com/group/sub/web',
      'github.com/acme/bare',
    ]);
    expect(values('type')).toEqual(['bugfix', 'documentation', 'migration', '']);
    expect(values('assignee')).toEqual(['', 'alice']);
    expect(values('status')).toEqual(['todo', 'in-progress']);
  });

  it('says when no task matches the filters', async () => {
    const { wrapper, router } = await mountView('/backlog?blocked=true', { items: [] });

    expect(wrapper.get('[data-testid="backlog-empty"]').text()).toContain(
      'No task matches the filters',
    );
    await wrapper.get('[data-testid="backlog-empty-clear"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.query).toEqual({});
  });

  it('warns about repositories in error, with a link to Repositories', async () => {
    const { wrapper } = await mountView('/backlog', {
      warnings: [
        { repo: BARE, code: 'missing-rules', message: 'github.com/acme/bare has no .kanbai.yaml.' },
        {
          repo: API,
          code: 'readiness-sync-failed',
          message: 'acme/api#12: the ready label could not be updated.',
        },
      ],
    });

    const banner = wrapper.get('[data-testid="repo-warnings"]');
    expect(banner.text()).toContain('One repository cannot be read: its tasks are missing.');
    expect(banner.findAll('[data-testid="repo-warning"]').map((w) => w.text())).toEqual([
      'github.com/acme/bare has no .kanbai.yaml.',
    ]);
    expect(banner.get('[data-testid="repo-warnings-link"]').attributes('href')).toBe(
      '/repositories',
    );
    expect(wrapper.findAll('[data-testid="task-warning"]').map((w) => w.text())).toEqual([
      'acme/api#12: the ready label could not be updated.',
    ]);
  });

  it('shows no repository banner when every repository is read', async () => {
    const { wrapper } = await mountView();

    expect(wrapper.find('[data-testid="repo-warnings"]').exists()).toBe(false);
  });

  it('creates a task, then shows it with a notice', async () => {
    const { wrapper, api, bodies } = await mountView('/backlog', {
      routes: { 'POST /api/tasks': created },
    });

    await wrapper.get('[data-testid="new-task-open"]').trigger('click');
    await flushPromises();
    expect(dialog()?.textContent).toContain('New task');
    // Repositories without valid rules cannot receive tasks.
    expect(
      [...(inDialog<HTMLSelectElement>('new-task-repo')?.options ?? [])].map((o) => o.value),
    ).toEqual(['', 'github.com/acme/api', 'gitlab.example.com/group/sub/web']);
    expect(inDialog<HTMLSelectElement>('new-task-priority')?.value).toBe('normal');

    setValue(inDialog('new-task-repo'), 'github.com/acme/api');
    await flushPromises();
    expect(
      [...(inDialog<HTMLSelectElement>('new-task-type')?.options ?? [])].map((o) => o.value),
    ).toEqual(['', 'bugfix', 'documentation']);
    setValue(inDialog('new-task-type'), 'bugfix');
    setValue(inDialog('new-task-priority'), 'high');
    setValue(inDialog('new-task-title'), 'Add a rate limit');
    setValue(inDialog('new-task-story-points'), '2,5');
    setValue(dialog()?.querySelector('[data-testid="markdown-input"]') ?? null, 'Too many tries.');
    setValue(inDialog('dod-text'), 'Login is limited to 5 tries');
    await flushPromises();
    inDialog('new-task-submit')?.click();
    await flushPromises();

    expect(bodies).toEqual([
      {
        key: 'POST /api/tasks',
        body: {
          repo: { host: 'github.com', path: 'acme/api' },
          title: 'Add a rate limit',
          type: 'bugfix',
          priority: 'high',
          description: 'Too many tries.',
          definitionOfDone: ['- [ ] Login is limited to 5 tries'],
          storyPoints: 2.5,
        },
      },
    ]);
    expect(dialog()).toBeNull();
    expect(wrapper.get('[data-testid="backlog-notice"]').text()).toContain('Created acme/api#13.');
    expect(wrapper.get('[data-testid="backlog-notice"] a').attributes('href')).toBe(
      '/tasks/acme/api%2313',
    );
    expect(api.requests.filter((r) => r === 'GET /api/backlog')).toHaveLength(2);
  });

  it('hints that the type needs story points for sprints', async () => {
    const { wrapper } = await mountView();
    await wrapper.get('[data-testid="new-task-open"]').trigger('click');
    await flushPromises();

    setValue(inDialog('new-task-repo'), 'github.com/acme/api');
    setValue(inDialog('new-task-type'), 'documentation');
    await flushPromises();
    expect(inDialog('new-task-points-hint')).toBeNull();

    setValue(inDialog('new-task-type'), 'bugfix');
    await flushPromises();
    expect(inDialog('new-task-points-hint')?.textContent).toContain(
      'bugfix tasks need story points to be planned in a sprint.',
    );
  });

  it('shows a dod-required refusal next to the Definition of Done', async () => {
    const { wrapper } = await mountView('/backlog', {
      routes: {
        'POST /api/tasks': () =>
          refusal('dod-required', 'The Definition of Done needs at least one criterion.'),
      },
    });
    await wrapper.get('[data-testid="new-task-open"]').trigger('click');
    await flushPromises();

    setValue(inDialog('new-task-repo'), 'github.com/acme/api');
    setValue(inDialog('new-task-type'), 'bugfix');
    setValue(inDialog('new-task-title'), 'Add a rate limit');
    await flushPromises();
    inDialog('new-task-submit')?.click();
    await flushPromises();

    expect(dialog()).not.toBeNull();
    const field = inDialog('new-task-dod');
    expect(field?.querySelector('[data-testid="new-task-error-dod"]')?.textContent?.trim()).toBe(
      'The Definition of Done needs at least one criterion.',
    );
    expect(inDialog('new-task-error')).toBeNull();
    expect(inDialog('new-task-error-title')).toBeNull();
  });

  it('shows other field refusals next to their field, and the rest under the form', async () => {
    let answer = refusal('invalid-title', 'The title cannot be empty.');
    const { wrapper } = await mountView('/backlog', {
      routes: { 'POST /api/tasks': () => answer },
    });
    await wrapper.get('[data-testid="new-task-open"]').trigger('click');
    await flushPromises();
    setValue(inDialog('new-task-repo'), 'github.com/acme/api');
    await flushPromises();

    inDialog('new-task-submit')?.click();
    await flushPromises();
    expect(inDialog('new-task-error-title')?.textContent?.trim()).toBe(
      'The title cannot be empty.',
    );

    answer = refusal('forge-error', 'GitHub answered 502.', 502);
    inDialog('new-task-submit')?.click();
    await flushPromises();
    expect(inDialog('new-task-error-title')).toBeNull();
    expect(inDialog('new-task-error')?.textContent?.trim()).toBe('GitHub answered 502.');

    setValue(inDialog('new-task-story-points'), 'three');
    inDialog('new-task-submit')?.click();
    await flushPromises();
    expect(inDialog('new-task-error-story-points')?.textContent?.trim()).toBe(
      'Enter a number of story points, 0 or more, or leave it empty.',
    );
  });

  it('sets the priority and the type from the row menu, then reads the backlog again', async () => {
    const { wrapper, api, bodies } = await mountView('/backlog', {
      routes: {
        'PUT /api/tasks/github.com/acme/api/12/priority': () =>
          Response.json({ task: task(), warnings: [] }),
        'PUT /api/tasks/gitlab.example.com/group/sub/web/7/type': () =>
          Response.json({ task: task(), warnings: [] }),
      },
    });

    const login = row(wrapper, 'acme/api#12');
    await login.get('[data-testid="row-menu-button"]').trigger('click');
    const priorities = login.findAll('[data-testid="menu-priority"]');
    expect(priorities.map((p) => [p.text(), p.attributes('aria-checked')])).toEqual([
      ['Critical', 'true'],
      ['High', 'false'],
      ['Normal', 'false'],
      ['Low', 'false'],
    ]);
    expect(login.findAll('[data-testid="menu-type"]').map((t) => t.text())).toEqual([
      'bugfix',
      'documentation',
    ]);
    await login.get('[data-testid="menu-priority"][data-value="low"]').trigger('click');
    await flushPromises();

    expect(login.find('[data-testid="row-menu"]').exists()).toBe(false);
    expect(wrapper.get('[data-testid="backlog-notice"]').text()).toBe(
      'acme/api#12: priority set to Low.',
    );

    const postgres = row(wrapper, 'group/sub/web#7');
    await postgres.get('[data-testid="row-menu-button"]').trigger('click');
    expect(postgres.findAll('[data-testid="menu-type"]').map((t) => t.text())).toEqual([
      'migration',
    ]);
    await postgres.get('[data-testid="menu-type"][data-value="migration"]').trigger('click');
    await flushPromises();

    expect(bodies).toEqual([
      { key: 'PUT /api/tasks/github.com/acme/api/12/priority', body: { priority: 'low' } },
      {
        key: 'PUT /api/tasks/gitlab.example.com/group/sub/web/7/type',
        body: { type: 'migration' },
      },
    ]);
    expect(api.requests.filter((r) => r === 'GET /api/backlog')).toHaveLength(3);
  });

  describe('active sprint', () => {
    const sprints = (list: unknown[]) => () =>
      Response.json({ sprints: list, warnings: [], repoWarnings: [] });
    const ACTIVE = {
      number: 5,
      state: 'active',
      repos: [],
      startedOn: '2026-11-16',
      closedOn: null,
    };

    it('links to the sprint start when no sprint is active', async () => {
      const { wrapper } = await mountView('/backlog', {
        routes: { 'GET /api/sprints': sprints([]) },
      });

      expect(wrapper.get('[data-testid="start-sprint-link"]').attributes('href')).toBe(
        '/sprints/start',
      );
      const login = row(wrapper, 'acme/api#12');
      await login.get('[data-testid="row-menu-button"]').trigger('click');
      expect(login.find('[data-testid="menu-add-to-sprint"]').exists()).toBe(false);
    });

    it('adds a task to the active sprint from the row menu', async () => {
      const { wrapper, bodies, api } = await mountView('/backlog', {
        items: [...ITEMS, task({ number: 9, title: 'Already in', milestone: 'Sprint 5' })],
        routes: {
          'GET /api/sprints': sprints([ACTIVE]),
          'POST /api/sprints/active/tasks': () =>
            Response.json({ sprint: 5, milestoneCreated: false, task: task(), warnings: [] }),
        },
      });

      expect(wrapper.find('[data-testid="start-sprint-link"]').exists()).toBe(false);
      expect(wrapper.get('[data-testid="active-sprint"]').text()).toBe('Sprint 5 is active.');

      const inSprint = row(wrapper, 'acme/api#9');
      await inSprint.get('[data-testid="row-menu-button"]').trigger('click');
      expect(inSprint.find('[data-testid="menu-add-to-sprint"]').exists()).toBe(false);

      const login = row(wrapper, 'acme/api#12');
      await login.get('[data-testid="row-menu-button"]').trigger('click');
      const add = login.get('[data-testid="menu-add-to-sprint"]');
      expect(add.text()).toBe('Add to active sprint (Sprint 5)');
      await add.trigger('click');
      await flushPromises();

      expect(bodies).toEqual([
        {
          key: 'POST /api/sprints/active/tasks',
          body: { repo: { host: 'github.com', path: 'acme/api' }, number: 12 },
        },
      ]);
      expect(wrapper.get('[data-testid="backlog-notice"]').text()).toBe(
        'acme/api#12 added to Sprint 5, as Not planned.',
      );
      expect(api.requests.filter((r) => r === 'GET /api/backlog')).toHaveLength(2);
    });

    it('shows why the task cannot be added', async () => {
      const { wrapper } = await mountView('/backlog', {
        routes: {
          'GET /api/sprints': sprints([ACTIVE]),
          'POST /api/sprints/active/tasks': () =>
            refusal('not-ready', 'acme/api#12 is not Ready for work: 1 of 2 approvals.', 409),
        },
      });

      const login = row(wrapper, 'acme/api#12');
      await login.get('[data-testid="row-menu-button"]').trigger('click');
      await login.get('[data-testid="menu-add-to-sprint"]').trigger('click');
      await flushPromises();

      expect(wrapper.get('[role="alert"][data-code="not-ready"]').text()).toContain(
        'acme/api#12 is not Ready for work: 1 of 2 approvals.',
      );
    });
  });

  it('shows a refused row change', async () => {
    const { wrapper } = await mountView('/backlog', {
      routes: {
        'PUT /api/tasks/github.com/acme/api/12/type': () =>
          refusal('unknown-type', 'documentation is not a type of acme/api.'),
      },
    });

    const login = row(wrapper, 'acme/api#12');
    await login.get('[data-testid="row-menu-button"]').trigger('click');
    await login.get('[data-testid="menu-type"][data-value="documentation"]').trigger('click');
    await flushPromises();

    expect(wrapper.get('[role="alert"][data-code="unknown-type"]').text()).toContain(
      'documentation is not a type of acme/api.',
    );
  });

  it('sets and removes the story points of a task', async () => {
    let answer = refusal('invalid-story-points', 'Story points must be 0 or more.');
    const { wrapper, bodies } = await mountView('/backlog', {
      routes: { 'PUT /api/tasks/github.com/acme/api/12/story-points': () => answer },
    });
    const login = row(wrapper, 'acme/api#12');

    await login.get('[data-testid="row-menu-button"]').trigger('click');
    await login.get('[data-testid="menu-story-points"]').trigger('click');
    await flushPromises();
    expect(inDialog<HTMLInputElement>('points-input')?.value).toBe('3');

    setValue(inDialog('points-input'), '5');
    inDialog('points-save')?.click();
    await flushPromises();
    expect(inDialog('points-error')?.textContent?.trim()).toBe('Story points must be 0 or more.');

    answer = Response.json({ task: task(), warnings: [] });
    inDialog('points-remove')?.click();
    await flushPromises();
    expect(dialog()).toBeNull();
    expect(wrapper.get('[data-testid="backlog-notice"]').text()).toBe(
      'acme/api#12: estimate removed.',
    );
    expect(bodies.map((b) => b.body)).toEqual([{ storyPoints: 5 }, { storyPoints: null }]);
  });

  it('drops an empty repository from the URL rather than sending it', async () => {
    const { backlogUrls } = await mountView('/backlog?repo&repo=github.com/acme/api&type=');

    expect(params(backlogUrls[0])).toEqual(['repo=github.com/acme/api', 'type=']);
  });

  it('shows the answer of the latest request when an older one answers last', async () => {
    let releaseFirst: (response: Response) => void = () => undefined;
    let calls = 0;
    const { wrapper } = await mountView('/backlog', {
      routes: {
        'GET /api/backlog': () => {
          calls += 1;
          if (calls === 1) {
            return new Promise<Response>((resolve) => (releaseFirst = resolve));
          }
          return Response.json({ items: [ITEMS[1]], warnings: [] });
        },
      },
    });
    expect(wrapper.find('[data-testid="backlog-list"]').exists()).toBe(false);

    await wrapper.get('[data-testid="filter-option-blocked"][data-value="true"]').setValue(true);
    await flushPromises();
    releaseFirst(Response.json({ items: ITEMS, warnings: [] }));
    await flushPromises();

    expect(
      wrapper.findAll('[data-testid="backlog-row"]').map((r) => r.attributes('data-ref')),
    ).toEqual(['group/sub/web#7']);
  });

  it('ignores the failure of an older request once a newer one answered', async () => {
    let releaseFirst: (response: Response) => void = () => undefined;
    let calls = 0;
    const { wrapper } = await mountView('/backlog', {
      routes: {
        'GET /api/backlog': () => {
          calls += 1;
          if (calls === 1) {
            return new Promise<Response>((resolve) => (releaseFirst = resolve));
          }
          return Response.json({ items: [ITEMS[1]], warnings: [] });
        },
      },
    });

    await wrapper.get('[data-testid="filter-option-blocked"][data-value="true"]').setValue(true);
    await flushPromises();
    releaseFirst(refusal('forge-error', 'GitHub answered 502.', 502));
    await flushPromises();

    expect(wrapper.findAll('[data-testid="backlog-row"]')).toHaveLength(1);
    expect(wrapper.find('[role="alert"][data-code="forge-error"]').exists()).toBe(false);
  });

  it('gives the focus back to the menu button after a menu action', async () => {
    const { wrapper } = await mountView('/backlog', {
      routes: {
        'PUT /api/tasks/github.com/acme/api/12/priority': () =>
          Response.json({ task: task(), warnings: [] }),
      },
    });
    const login = row(wrapper, 'acme/api#12');
    const button = login.get('[data-testid="row-menu-button"]').element;

    await login.get('[data-testid="row-menu-button"]').trigger('click');
    await flushPromises();
    expect(document.activeElement?.getAttribute('data-testid')).toBe('menu-priority');
    await login.get('[data-testid="menu-priority"][data-value="low"]').trigger('click');
    await flushPromises();
    expect(document.activeElement).toBe(button);

    await login.get('[data-testid="row-menu-button"]').trigger('click');
    await login.get('[data-testid="menu-story-points"]').trigger('click');
    await flushPromises();
    inDialog('points-cancel')?.click();
    await flushPromises();
    expect(dialog()).toBeNull();
    expect(document.activeElement).toBe(button);
  });

  it('links to the issue on its forge', async () => {
    const { wrapper } = await mountView();

    const postgres = row(wrapper, 'group/sub/web#7');
    await postgres.get('[data-testid="row-menu-button"]').trigger('click');
    const link = postgres.get('[data-testid="menu-open-forge"]');
    expect(link.text()).toBe('Open on GitLab');
    expect(link.attributes('href')).toBe('https://gitlab.example.com/group/sub/web/issues/7');
    expect(link.attributes('target')).toBe('_blank');
  });

  it('shows why the backlog cannot be read', async () => {
    const { wrapper } = await mountView('/backlog', {
      routes: {
        'GET /api/backlog': () =>
          Response.json(
            {
              error: {
                code: 'forge-auth',
                message: 'GitHub refused the token.',
                details: { login: 'gh auth login --hostname github.com' },
              },
            },
            { status: 401 },
          ),
      },
    });

    expect(wrapper.get('[role="alert"][data-code="forge-auth"]').text()).toContain(
      'gh auth login --hostname github.com',
    );
  });
});
