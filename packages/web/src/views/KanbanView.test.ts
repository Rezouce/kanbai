import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '../router.js';
import { fakeApi, type FakeRoutes } from '../testing/fake-api.js';
import KanbanView from './KanbanView.vue';

const API = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
const WEB = { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/sub/web' } as const;

const REPOS = {
  repos: [
    {
      repo: API,
      rules: {
        status: 'ok',
        rules: { version: 1, types: { bugfix: { approvals: 2, storyPoints: 'required' } } },
      },
    },
    {
      repo: WEB,
      rules: {
        status: 'ok',
        rules: { version: 1, types: { migration: { approvals: 0, storyPoints: 'optional' } } },
      },
    },
  ],
};

const alice = { login: 'alice', name: 'Alice Martin', avatarUrl: 'https://avatars.example/alice' };

const SPRINT = {
  number: 12,
  state: 'open',
  repos: [{ repo: API, state: 'open', startedOn: '2026-11-16', closedOn: null }],
  startedOn: '2026-11-16',
  closedOn: null,
};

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
    milestone: { number: 4, title: 'Sprint 12', state: 'open' },
    ready: false,
    readyReasons: [],
    approvals: { valid: 2, stale: 0, required: 2 },
    anomalies: [],
    planned: true,
    ...overrides,
  };
}

const TASKS = [
  task({ number: 12, title: 'Fix the login', ready: true }),
  task({ number: 13, title: 'Rate limit', status: 'in-progress', assignee: alice }),
  task({
    repo: WEB,
    number: 7,
    title: 'Move to Postgres',
    type: 'migration',
    blocked: true,
    ready: true,
    planned: false,
  }),
  task({ number: 14, title: 'Old endpoint', status: 'done', estimate: 5 }),
  task({ number: 15, title: 'Dropped idea', status: 'abandoned', estimate: null }),
];

interface Options {
  /** Body of `GET /api/sprints/active`, or one per read (the last one repeats). */
  body?: unknown;
  bodies?: unknown[];
  routes?: FakeRoutes;
}

async function mountView(path = '/kanban', options: Options = {}) {
  const boardUrls: URL[] = [];
  const bodies: { key: string; body: unknown }[] = [];
  const record = (key: string, answer: FakeRoutes[string]) => async (request: Request) => {
    const text = await request.clone().text();
    bodies.push({ key, body: text === '' ? null : JSON.parse(text) });
    return answer(request);
  };
  const api = fakeApi({
    'GET /api/repos': () => Response.json(REPOS),
    'GET /api/sprints/active': (request) => {
      boardUrls.push(new URL(request.url));
      const read = options.bodies?.[Math.min(boardUrls.length, options.bodies.length) - 1];
      return Response.json(
        read ?? options.body ?? { sprint: SPRINT, tasks: TASKS, sprintWarnings: [], warnings: [] },
      );
    },
    ...Object.fromEntries(
      Object.entries(options.routes ?? {}).map(([key, answer]) => [key, record(key, answer)]),
    ),
  });
  const router = createAppRouter(createMemoryHistory());
  await router.push(path);
  const wrapper = mount(KanbanView, {
    global: { plugins: [router], provide: api.provide },
    attachTo: document.body,
  });
  await flushPromises();
  return { wrapper, router, api, boardUrls, bodies };
}

type Wrapper = Awaited<ReturnType<typeof mountView>>['wrapper'];

const card = (wrapper: Wrapper, ref: string) =>
  wrapper.get(`[data-testid="kanban-card"][data-ref="${ref}"]`);
const column = (wrapper: Wrapper, status: string) =>
  wrapper.get(`[data-testid="kanban-column"][data-status="${status}"]`);
const refsOf = (wrapper: Wrapper, status: string) =>
  column(wrapper, status)
    .findAll('[data-testid="kanban-card"]')
    .map((item) => item.attributes('data-ref'));
const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]');
const inDialog = <E extends HTMLElement = HTMLElement>(testId: string) =>
  dialog()?.querySelector<E>(`[data-testid="${testId}"]`) ?? null;

async function openMenu(wrapper: Wrapper, ref: string) {
  await card(wrapper, ref).get('[data-testid="card-menu-button"]').trigger('click');
  return card(wrapper, ref).get('[data-testid="card-menu"]');
}

const written = (ref: string) => ({ task: task({ ref }), warnings: [] });

afterEach(() => {
  document.body.innerHTML = '';
});

describe('KanbanView', () => {
  it('puts the tasks of the active sprint in three columns, in the order given', async () => {
    const { wrapper } = await mountView();

    expect(wrapper.get('[data-testid="kanban-sprint"]').text()).toBe('Sprint 12');
    expect(wrapper.findAll('[data-testid="kanban-column-title"]').map((t) => t.text())).toEqual([
      'To do',
      'In progress',
      'Done',
    ]);
    expect(refsOf(wrapper, 'todo')).toEqual(['acme/api#12', 'group/sub/web#7']);
    expect(refsOf(wrapper, 'in-progress')).toEqual(['acme/api#13']);
    expect(refsOf(wrapper, 'done')).toEqual(['acme/api#14', 'acme/api#15']);
    expect(column(wrapper, 'done').get('[data-testid="kanban-column-count"]').text()).toBe('· 2');
  });

  it('shows the abandoned tasks in Done with an Abandoned badge', async () => {
    const { wrapper } = await mountView();

    expect(card(wrapper, 'acme/api#15').find('[data-testid="card-abandoned"]').exists()).toBe(true);
    expect(card(wrapper, 'acme/api#14').find('[data-testid="card-abandoned"]').exists()).toBe(
      false,
    );
  });

  it('shows the repository, number, title, type, estimate, assignee and Not planned badge', async () => {
    const { wrapper } = await mountView();

    const started = card(wrapper, 'acme/api#13');
    expect(started.get('[data-testid="card-repo"]').text()).toBe('github.com/acme/api');
    expect(started.get('[data-testid="card-number"]').text()).toBe('#13');
    expect(started.get('[data-testid="card-title"]').text()).toBe('Rate limit');
    expect(started.get('[data-testid="card-title"]').attributes('href')).toBe(
      '/tasks/acme/api%2313',
    );
    expect(started.get('[data-testid="card-type"]').text()).toBe('bugfix');
    expect(started.get('[data-testid="card-estimate"]').text()).toBe('3 pts');
    expect(started.get('[data-testid="card-assignee"]').attributes('data-login')).toBe('alice');
    expect(started.find('[data-testid="card-not-planned"]').exists()).toBe(false);

    expect(card(wrapper, 'group/sub/web#7').find('[data-testid="card-not-planned"]').exists()).toBe(
      true,
    );
    expect(card(wrapper, 'acme/api#15').get('[data-testid="card-estimate"]').text()).toBe('-');
  });

  it('styles a blocked card, its Blocked badge first and without Ready', async () => {
    const { wrapper } = await mountView();

    const blocked = card(wrapper, 'group/sub/web#7');
    expect(blocked.attributes('data-blocked')).toBe('true');
    expect(blocked.classes()).toEqual(
      expect.arrayContaining(['bg-danger-soft', 'border-l-danger']),
    );
    const badges = blocked
      .findAll('[data-testid^="card-"]')
      .map((b) => b.attributes('data-testid'));
    expect(badges[0]).toBe('card-blocked');
    expect(blocked.find('[data-testid="card-ready"]').exists()).toBe(false);

    const ready = card(wrapper, 'acme/api#12');
    expect(ready.attributes('data-blocked')).toBe('false');
    expect(ready.classes()).not.toContain('bg-danger-soft');
    expect(ready.find('[data-testid="card-ready"]').exists()).toBe(true);
  });

  it('never shows the Definition of Done on a card', async () => {
    const { wrapper } = await mountView();

    expect(wrapper.text()).not.toContain('Definition of Done');
  });

  it('offers the actions that follow the status', async () => {
    const { wrapper } = await mountView();
    const actions = async (ref: string) =>
      (await openMenu(wrapper, ref))
        .findAll('[role="menuitem"]')
        .map((item) => item.attributes('data-testid'));

    expect(await actions('acme/api#12')).toEqual([
      'menu-start',
      'menu-done',
      'menu-block',
      'menu-open',
    ]);
    expect(await actions('acme/api#13')).toEqual([
      'menu-todo',
      'menu-done',
      'menu-block',
      'menu-open',
    ]);
    expect(await actions('group/sub/web#7')).toEqual([
      'menu-start',
      'menu-done',
      'menu-unblock',
      'menu-open',
    ]);
    expect(await actions('acme/api#14')).toEqual(['menu-open']);
  });

  it.each([
    ['acme/api#12', 'menu-start', 'POST /api/tasks/github.com/acme/api/12/start', 'started'],
    ['acme/api#13', 'menu-todo', 'POST /api/tasks/github.com/acme/api/13/todo', 'To do'],
    ['acme/api#13', 'menu-done', 'POST /api/tasks/github.com/acme/api/13/done', 'marked done'],
    [
      'group/sub/web#7',
      'menu-unblock',
      'POST /api/tasks/gitlab.example.com/group/sub/web/7/unblock',
      'unblocked',
    ],
  ])('%s: %s calls %s and reads the board again', async (ref, action, route, message) => {
    const { wrapper, api, boardUrls } = await mountView('/kanban', {
      routes: { [route]: () => Response.json(written(ref)) },
    });

    await (await openMenu(wrapper, ref)).get(`[data-testid="${action}"]`).trigger('click');
    await flushPromises();

    expect(api.requests).toContain(route);
    expect(boardUrls).toHaveLength(2);
    expect(wrapper.get('[data-testid="kanban-notice"]').text()).toContain(message);
  });

  it('blocks a task with the reason typed', async () => {
    const route = 'POST /api/tasks/github.com/acme/api/12/block';
    const { wrapper, bodies } = await mountView('/kanban', {
      routes: { [route]: () => Response.json(written('acme/api#12')) },
    });

    await (
      await openMenu(wrapper, 'acme/api#12')
    )
      .get('[data-testid="menu-block"]')
      .trigger('click');
    await flushPromises();
    const confirm = inDialog<HTMLButtonElement>('block-confirm');
    expect(confirm?.disabled).toBe(true);
    const reason = inDialog<HTMLTextAreaElement>('block-reason');
    if (reason === null) throw new Error('No reason field.');
    reason.value = 'Waiting for the staging database.';
    reason.dispatchEvent(new Event('input'));
    await flushPromises();
    confirm?.click();
    await flushPromises();

    expect(bodies).toEqual([{ key: route, body: { reason: 'Waiting for the staging database.' } }]);
    expect(dialog()).toBeNull();
    expect(wrapper.get('[data-testid="kanban-notice"]').text()).toContain('acme/api#12 blocked.');
  });

  it('asks before taking over a task assigned to someone else', async () => {
    const route = 'POST /api/tasks/github.com/acme/api/12/start';
    const { wrapper, bodies } = await mountView('/kanban', {
      routes: {
        [route]: async (request) => {
          const body = (await request.json()) as { takeOver?: boolean };
          return body.takeOver === true
            ? Response.json(written('acme/api#12'))
            : Response.json(
                {
                  error: {
                    code: 'assigned-to-someone-else',
                    message: 'acme/api#12 is assigned to bob.',
                    details: { assignees: [{ login: 'bob' }] },
                  },
                },
                { status: 409 },
              );
        },
      },
    });

    await (
      await openMenu(wrapper, 'acme/api#12')
    )
      .get('[data-testid="menu-start"]')
      .trigger('click');
    await flushPromises();
    expect(inDialog('take-over-message')?.textContent).toContain('assigned to bob');
    inDialog<HTMLButtonElement>('take-over-confirm')?.click();
    await flushPromises();

    expect(bodies.map((entry) => entry.body)).toEqual([{}, { takeOver: true }]);
    expect(dialog()).toBeNull();
    expect(wrapper.get('[data-testid="kanban-notice"]').text()).toContain('started');
  });

  it('shows a refusal and reads the board again', async () => {
    const route = 'POST /api/tasks/github.com/acme/api/13/done';
    const { wrapper, boardUrls } = await mountView('/kanban', {
      routes: {
        [route]: () =>
          Response.json(
            { error: { code: 'already-closed', message: 'acme/api#13 is already closed.' } },
            { status: 409 },
          ),
      },
    });

    await (
      await openMenu(wrapper, 'acme/api#13')
    )
      .get('[data-testid="menu-done"]')
      .trigger('click');
    await flushPromises();

    expect(wrapper.get('[role="alert"]').text()).toContain('acme/api#13 is already closed.');
    expect(boardUrls).toHaveLength(2);
  });

  it('gives the focus back to the card after it moved to another column', async () => {
    const started = TASKS.map((item) =>
      item.number === 12 && item.repo === API ? { ...item, status: 'in-progress' } : item,
    );
    const route = 'POST /api/tasks/github.com/acme/api/12/start';
    const { wrapper } = await mountView('/kanban', {
      bodies: [
        { sprint: SPRINT, tasks: TASKS, sprintWarnings: [], warnings: [] },
        { sprint: SPRINT, tasks: started, sprintWarnings: [], warnings: [] },
      ],
      routes: { [route]: () => Response.json(written('acme/api#12')) },
    });
    const before = card(wrapper, 'acme/api#12').get('[data-testid="card-menu-button"]').element;

    await (
      await openMenu(wrapper, 'acme/api#12')
    )
      .get('[data-testid="menu-start"]')
      .trigger('click');
    await flushPromises();

    expect(refsOf(wrapper, 'in-progress')).toEqual(['acme/api#12', 'acme/api#13']);
    const after = card(wrapper, 'acme/api#12').get('[data-testid="card-menu-button"]').element;
    expect(after).not.toBe(before);
    expect(document.activeElement).toBe(after);
  });

  it('shows a Block refusal in its dialog and reads the board again when it closes', async () => {
    const route = 'POST /api/tasks/github.com/acme/api/12/block';
    const { wrapper, boardUrls } = await mountView('/kanban', {
      routes: {
        [route]: () =>
          Response.json(
            { error: { code: 'already-blocked', message: 'acme/api#12 is already blocked.' } },
            { status: 409 },
          ),
      },
    });

    await (
      await openMenu(wrapper, 'acme/api#12')
    )
      .get('[data-testid="menu-block"]')
      .trigger('click');
    await flushPromises();
    const reason = inDialog<HTMLTextAreaElement>('block-reason');
    if (reason === null) throw new Error('No reason field.');
    reason.value = 'Waiting.';
    reason.dispatchEvent(new Event('input'));
    await flushPromises();
    inDialog<HTMLButtonElement>('block-confirm')?.click();
    await flushPromises();

    expect(dialog()?.textContent).toContain('acme/api#12 is already blocked.');
    expect(boardUrls).toHaveLength(1);
    expect(wrapper.find('[data-testid="kanban-notice"]').exists()).toBe(false);

    inDialog<HTMLButtonElement>('block-cancel')?.click();
    await flushPromises();

    expect(dialog()).toBeNull();
    expect(boardUrls).toHaveLength(2);
  });

  it('shows a take-over refusal in its dialog and reads the board again when it closes', async () => {
    const route = 'POST /api/tasks/github.com/acme/api/12/start';
    const { wrapper, boardUrls } = await mountView('/kanban', {
      routes: {
        [route]: async (request) => {
          const body = (await request.json()) as { takeOver?: boolean };
          return Response.json(
            body.takeOver === true
              ? { error: { code: 'task-closed', message: 'acme/api#12 is closed.' } }
              : {
                  error: {
                    code: 'assigned-to-someone-else',
                    message: 'acme/api#12 is assigned to bob.',
                    details: { assignees: [{ login: 'bob' }] },
                  },
                },
            { status: 409 },
          );
        },
      },
    });

    await (
      await openMenu(wrapper, 'acme/api#12')
    )
      .get('[data-testid="menu-start"]')
      .trigger('click');
    await flushPromises();
    inDialog<HTMLButtonElement>('take-over-confirm')?.click();
    await flushPromises();

    expect(dialog()?.textContent).toContain('acme/api#12 is closed.');
    expect(boardUrls).toHaveLength(1);

    inDialog<HTMLButtonElement>('take-over-cancel')?.click();
    await flushPromises();

    expect(dialog()).toBeNull();
    expect(boardUrls).toHaveLength(2);
  });

  it('reads the board again when a take-over is cancelled', async () => {
    const route = 'POST /api/tasks/github.com/acme/api/12/start';
    const { wrapper, boardUrls, bodies } = await mountView('/kanban', {
      routes: {
        [route]: () =>
          Response.json(
            {
              error: {
                code: 'assigned-to-someone-else',
                message: 'acme/api#12 is assigned to bob.',
                details: { assignees: [{ login: 'bob' }] },
              },
            },
            { status: 409 },
          ),
      },
    });

    await (
      await openMenu(wrapper, 'acme/api#12')
    )
      .get('[data-testid="menu-start"]')
      .trigger('click');
    await flushPromises();
    expect(boardUrls).toHaveLength(1);
    inDialog<HTMLButtonElement>('take-over-cancel')?.click();
    await flushPromises();

    expect(dialog()).toBeNull();
    expect(bodies).toHaveLength(1);
    expect(boardUrls).toHaveLength(2);
  });

  it('offers Unblock on a closed task that is still blocked', async () => {
    const closed = task({ number: 16, status: 'done', blocked: true });
    const route = 'POST /api/tasks/github.com/acme/api/16/unblock';
    const { wrapper, api } = await mountView('/kanban', {
      body: { sprint: SPRINT, tasks: [closed], sprintWarnings: [], warnings: [] },
      routes: { [route]: () => Response.json(written('acme/api#16')) },
    });

    const menu = await openMenu(wrapper, 'acme/api#16');
    expect(menu.findAll('[role="menuitem"]').map((item) => item.attributes('data-testid'))).toEqual(
      ['menu-unblock', 'menu-open'],
    );
    await menu.get('[data-testid="menu-unblock"]').trigger('click');
    await flushPromises();

    expect(api.requests).toContain(route);
  });

  it('opens the task detail from the menu', async () => {
    const { wrapper, router } = await mountView();

    await (
      await openMenu(wrapper, 'group/sub/web#7')
    )
      .get('[data-testid="menu-open"]')
      .trigger('click');
    await flushPromises();

    expect(router.currentRoute.value.path).toBe('/tasks/group/sub/web%237');
  });

  it('keeps the filters in the URL and sends them to the API', async () => {
    const { wrapper, router, boardUrls } = await mountView(
      '/kanban?status=done&status=abandoned&assignee=&priority=high',
    );

    expect(boardUrls[0]?.searchParams.getAll('status')).toEqual(['done', 'abandoned']);
    expect(boardUrls[0]?.searchParams.getAll('assignee')).toEqual(['']);
    // The backlog's other filters are not the Kanban's.
    expect(boardUrls[0]?.searchParams.has('priority')).toBe(false);
    expect(
      wrapper.findAll('[data-testid^="filter-toggle-"]').map((t) => t.attributes('data-testid')),
    ).toEqual([
      'filter-toggle-repo',
      'filter-toggle-type',
      'filter-toggle-assignee',
      'filter-toggle-status',
    ]);

    await wrapper.get('[data-testid="filter-toggle-repo"]').trigger('click');
    await wrapper
      .get('[data-testid="filter-option-repo"][data-value="github.com/acme/api"]')
      .setValue(true);
    await flushPromises();

    expect(router.currentRoute.value.query).toEqual({
      repo: ['github.com/acme/api'],
      assignee: [''],
      status: ['done', 'abandoned'],
    });
    expect(boardUrls.at(-1)?.searchParams.getAll('repo')).toEqual(['github.com/acme/api']);
  });

  it('links the meeting report of the sprint with the current filters', async () => {
    const { wrapper } = await mountView('/kanban?type=bugfix&status=todo');

    expect(wrapper.get('[data-testid="kanban-report-link"]').attributes('href')).toBe(
      '/sprints/12/report?type=bugfix&status=todo',
    );
  });

  it('says when no task matches the filters', async () => {
    const { wrapper } = await mountView('/kanban?type=bugfix', {
      body: { sprint: SPRINT, tasks: [], sprintWarnings: [], warnings: [] },
    });

    expect(wrapper.find('[data-testid="kanban-no-match"]').exists()).toBe(true);
    await wrapper.get('[data-testid="kanban-clear"]').trigger('click');
    await flushPromises();
    expect(wrapper.vm.$route.query).toEqual({});
  });

  it('shows empty columns when the sprint has no task', async () => {
    const { wrapper } = await mountView('/kanban', {
      body: { sprint: SPRINT, tasks: [], sprintWarnings: [], warnings: [] },
    });

    expect(wrapper.findAll('[data-testid="kanban-column-empty"]')).toHaveLength(3);
  });

  it('links to the sprint start when no sprint is active', async () => {
    const { wrapper } = await mountView('/kanban', {
      body: { sprint: null, tasks: [], sprintWarnings: [], warnings: [] },
    });

    expect(wrapper.get('[data-testid="kanban-empty"]').text()).toContain('No active sprint');
    expect(wrapper.get('[data-testid="kanban-start-sprint"]').attributes('href')).toBe(
      '/sprints/start',
    );
    expect(wrapper.find('[data-testid="kanban-board"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="kanban-report-link"]').exists()).toBe(false);
  });

  it('warns about several open sprints and about milestones that disagree', async () => {
    const { wrapper } = await mountView('/kanban', {
      body: {
        sprint: SPRINT,
        tasks: TASKS,
        sprintWarnings: [
          {
            code: 'multiple-open',
            sprints: [12, 11],
            message: 'Sprints 12, 11 all have open milestones.',
          },
          {
            code: 'mixed-state',
            sprint: 12,
            open: [API],
            closed: [WEB],
            message: 'Sprint 12 is open in acme/api but closed in group/sub/web.',
          },
        ],
        warnings: [
          { code: 'unreachable', repo: WEB, message: 'gitlab.example.com cannot be reached.' },
        ],
      },
    });

    const warnings = wrapper.findAll('[data-testid="sprint-warning"]');
    expect(warnings.map((w) => w.attributes('data-code'))).toEqual([
      'multiple-open',
      'mixed-state',
    ]);
    expect(warnings[1]?.text()).toContain('closed in group/sub/web');
    expect(wrapper.get('[data-testid="repo-warning"]').text()).toContain('cannot be reached');
    // The board still shows what could be read.
    expect(wrapper.findAll('[data-testid="kanban-card"]')).toHaveLength(5);
  });

  it('says when the board cannot be read', async () => {
    const api = fakeApi({
      'GET /api/repos': () => Response.json(REPOS),
      'GET /api/sprints/active': () =>
        Response.json(
          { error: { code: 'forge-error', message: 'GitHub is down.' } },
          { status: 502 },
        ),
    });
    const router = createAppRouter(createMemoryHistory());
    await router.push('/kanban');
    const wrapper = mount(KanbanView, { global: { plugins: [router], provide: api.provide } });
    await flushPromises();

    expect(wrapper.get('[role="alert"]').text()).toContain('GitHub is down.');
  });
});
