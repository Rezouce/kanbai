import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { fakeApi, type FakeRoutes } from '../../testing/fake-api.js';
import TaskSidePanel from './TaskSidePanel.vue';
import type { TaskBody, TaskDetail } from './task.js';

const REPO = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
const TASK_URL = '/api/tasks/github.com/acme/api/12';
const TYPES = ['bugfix', 'technical-debt'];

const user = (login: string) => ({
  login,
  name: null,
  avatarUrl: `https://avatars.example/${login}`,
});

function makeTask(overrides: Partial<TaskDetail> = {}): TaskDetail {
  return {
    ref: 'acme/api#12',
    repo: REPO,
    number: 12,
    title: 'Fix the login',
    url: 'https://github.com/acme/api/issues/12',
    createdAt: '2026-11-01T09:00:00Z',
    updatedAt: '2026-11-03T10:00:00Z',
    status: 'todo',
    blocked: false,
    paused: false,
    type: 'bugfix',
    team: null,
    otherSprint: null,
    missingStoryPoints: false,
    priority: 'high',
    estimate: 3,
    assignee: null,
    milestone: 'Sprint 5',
    ready: false,
    readyReasons: [
      { code: 'missing-approvals', have: 1, need: 2, message: '1 of 2 required approvals.' },
    ],
    approvals: { valid: 1, stale: 1, required: 2, validBy: [] },
    anomalies: [],
    authorLogin: 'bob',
    description: '',
    uploadsUrl: null,
    definitionOfDone: { text: '', criteria: [] },
    comments: [],
    approvers: {
      valid: [{ user: 'carol', createdAt: '2026-11-04T10:00:00Z' }],
      stale: [{ user: 'dave', createdAt: '2026-11-02T10:00:00Z' }],
    },
    blockHistory: [],
    sprintHistory: [],
    closingChangeRequests: [],
    timeTracking: { running: false, intervals: [] },
    ...overrides,
  };
}

function refusal(code: string, message: string) {
  return Response.json({ error: { code, message } }, { status: 422 });
}

/** A route that records the JSON bodies it received and answers the task changed by `change`. */
function route(log: unknown[], change: Partial<TaskDetail> = {}) {
  return async (request: Request) => {
    const text = await request.text();
    log.push(text === '' ? null : JSON.parse(text));
    return Response.json({ task: makeTask(change), warnings: [] });
  };
}

/** Routes that hold their answers until the test gives them, in the order they were asked. */
function held() {
  const waiting: ((response: Response) => void)[] = [];
  return {
    route: () => new Promise<Response>((resolve) => waiting.push(resolve)),
    answer: (response: Response) => waiting.shift()?.(response),
  };
}

interface Props {
  task: TaskDetail;
  me: string | null;
  types?: readonly string[];
  teams?: readonly string[] | null;
}

function mountPanel({ types = TYPES, ...props }: Props, routes: FakeRoutes = {}) {
  const api = fakeApi(routes);
  const wrapper = mount(TaskSidePanel, {
    props: { types, ...props },
    global: { provide: api.provide },
    attachTo: document.body,
  });
  return { wrapper, api };
}

type Wrapper = ReturnType<typeof mountPanel>['wrapper'];

const field = <E extends HTMLElement = HTMLSelectElement>(wrapper: Wrapper, name: string) =>
  wrapper.get<E>(`[data-testid="field-${name}"]`);
const state = (wrapper: Wrapper, testId: string) =>
  wrapper.get(`[data-testid="${testId}"]`).attributes('data-state');
const banner = (wrapper: Wrapper) => wrapper.find('[role="alert"]');
const optionsOf = (wrapper: Wrapper, name: string) =>
  field(wrapper, name)
    .findAll('option')
    .map((option) => option.text());

afterEach(() => {
  document.body.innerHTML = '';
});

describe('TaskSidePanel', () => {
  describe('details', () => {
    it("shows the repository's types, and the task's own one when the rules do not list it", () => {
      expect(optionsOf(mountPanel({ task: makeTask(), me: null }).wrapper, 'type')).toEqual(TYPES);
      expect(
        optionsOf(mountPanel({ task: makeTask({ type: 'spike' }), me: null }).wrapper, 'type'),
      ).toEqual([...TYPES, 'spike (unknown)']);
      expect(
        optionsOf(mountPanel({ task: makeTask({ type: null }), me: null }).wrapper, 'type'),
      ).toEqual(['No single type', ...TYPES]);
    });

    it('shows the team field only when the repository declares teams', () => {
      expect(
        mountPanel({ task: makeTask(), me: null })
          .wrapper.find('[data-testid="field-team"]')
          .exists(),
      ).toBe(false);
      const { wrapper } = mountPanel({
        task: makeTask({ team: 'mobile' }),
        me: null,
        teams: ['api', 'web'],
      });
      expect(optionsOf(wrapper, 'team')).toEqual(['api', 'web', 'mobile (unknown)']);
    });

    it('shows the new value at once, a spinner while it is written, then a check', async () => {
      const write = held();
      const { wrapper } = mountPanel(
        { task: makeTask(), me: null },
        { [`PUT ${TASK_URL}/priority`]: write.route },
      );

      await field(wrapper, 'priority').setValue('critical');
      await flushPromises();
      expect(field(wrapper, 'priority').element.value).toBe('critical');
      expect(state(wrapper, 'field-priority-status')).toBe('saving');

      write.answer(Response.json({ task: makeTask({ priority: 'critical' }), warnings: [] }));
      await flushPromises();
      expect(state(wrapper, 'field-priority-status')).toBe('saved');
      expect(wrapper.emitted<[TaskBody]>('updated')?.[0]?.[0].task.priority).toBe('critical');
    });

    it('puts a refused value back and says why under the panel', async () => {
      const { wrapper } = mountPanel(
        { task: makeTask(), me: null },
        { [`PUT ${TASK_URL}/type`]: () => refusal('unknown-type', 'Unknown type technical-debt.') },
      );

      await field(wrapper, 'type').setValue('technical-debt');
      await flushPromises();

      expect(field(wrapper, 'type').element.value).toBe('bugfix');
      expect(state(wrapper, 'field-type-status')).toBe('failed');
      expect(banner(wrapper).text()).toContain('Not saved.');
      expect(banner(wrapper).text()).toContain('Unknown type technical-debt.');
      expect(wrapper.emitted('updated')).toBeUndefined();
    });

    it('writes the fields one after the other, in the order they were changed', async () => {
      const write = held();
      const { wrapper, api } = mountPanel(
        { task: makeTask(), me: null },
        { [`PUT ${TASK_URL}/type`]: write.route, [`PUT ${TASK_URL}/priority`]: write.route },
      );

      await field(wrapper, 'type').setValue('technical-debt');
      await field(wrapper, 'priority').setValue('low');
      await flushPromises();
      // The priority waits for the type to be written.
      expect(api.requests).toEqual([`PUT ${TASK_URL}/type`]);
      expect(state(wrapper, 'field-priority-status')).toBe('saving');

      write.answer(Response.json({ task: makeTask({ type: 'technical-debt' }), warnings: [] }));
      await flushPromises();
      expect(api.requests).toEqual([`PUT ${TASK_URL}/type`, `PUT ${TASK_URL}/priority`]);

      write.answer(
        Response.json({
          task: makeTask({ type: 'technical-debt', priority: 'low' }),
          warnings: [],
        }),
      );
      await flushPromises();
      const updates = wrapper.emitted<[TaskBody]>('updated') ?? [];
      expect(updates.map(([update]) => update.task.priority)).toEqual(['high', 'low']);
    });

    it('writes only the last value chosen while an earlier one is still written', async () => {
      const write = held();
      const bodies: unknown[] = [];
      const { wrapper, api } = mountPanel(
        { task: makeTask(), me: null },
        {
          [`PUT ${TASK_URL}/type`]: write.route,
          [`PUT ${TASK_URL}/priority`]: async (request) => {
            bodies.push(await request.json());
            return Response.json({ task: makeTask(), warnings: [] });
          },
        },
      );

      await field(wrapper, 'type').setValue('technical-debt');
      await field(wrapper, 'priority').setValue('low');
      await field(wrapper, 'priority').setValue('critical');
      write.answer(Response.json({ task: makeTask(), warnings: [] }));
      await flushPromises();

      expect(api.requests).toEqual([`PUT ${TASK_URL}/type`, `PUT ${TASK_URL}/priority`]);
      expect(bodies).toEqual([{ priority: 'critical' }]);
      expect(field(wrapper, 'priority').element.value).toBe('critical');
    });
  });

  describe('story points', () => {
    async function commit(wrapper: Wrapper, text: string) {
      const input = field<HTMLInputElement>(wrapper, 'story-points');
      await input.setValue(text);
      await input.trigger('change');
      await flushPromises();
    }

    it('writes a decimal with a comma, and none when emptied', async () => {
      const bodies: unknown[] = [];
      const { wrapper } = mountPanel(
        { task: makeTask(), me: null },
        { [`PUT ${TASK_URL}/story-points`]: route(bodies) },
      );

      await commit(wrapper, '2,5');
      await commit(wrapper, ' ');

      expect(bodies).toEqual([{ storyPoints: 2.5 }, { storyPoints: null }]);
    });

    it('writes nothing for a value that is not a number, and says so', async () => {
      const { wrapper, api } = mountPanel({ task: makeTask(), me: null });

      await commit(wrapper, 'three');

      expect(api.requests).toEqual([]);
      expect(field<HTMLInputElement>(wrapper, 'story-points').element.value).toBe('3');
      expect(banner(wrapper).text()).toContain('"three" is not a number.');
    });

    it('writes nothing when the value did not change', async () => {
      const { wrapper, api } = mountPanel({ task: makeTask(), me: null });

      await commit(wrapper, '3');

      expect(api.requests).toEqual([]);
    });
  });

  describe('assignee', () => {
    it('reads the users once, on the first focus, and assigns the one picked', async () => {
      const bodies: unknown[] = [];
      const { wrapper, api } = mountPanel(
        { task: makeTask(), me: 'alice' },
        {
          [`GET ${TASK_URL}/assignees`]: () =>
            Response.json({ users: [user('carol'), user('dave')] }),
          [`POST ${TASK_URL}/assign`]: route(bodies, { assignee: user('carol') }),
        },
      );
      const login = wrapper.get('[data-testid="assign-login"]');

      await login.trigger('focus');
      await login.trigger('blur');
      await login.trigger('focus');
      await flushPromises();
      expect(api.requests).toEqual([`GET ${TASK_URL}/assignees`]);

      await wrapper.get('[data-testid="assign-candidate"][data-login="carol"]').trigger('click');
      await flushPromises();

      expect(bodies).toEqual([{ login: 'carol' }]);
      expect(wrapper.get('[data-testid="assignee-login"]').text()).toBe('carol');
    });

    it('reads the users again on the next focus when they could not be read', async () => {
      let reads = 0;
      const { wrapper } = mountPanel(
        { task: makeTask(), me: null },
        {
          [`GET ${TASK_URL}/assignees`]: () =>
            ++reads === 1
              ? refusal('forge-unavailable', 'GitHub does not answer.')
              : Response.json({ users: [user('carol')] }),
        },
      );
      const login = wrapper.get('[data-testid="assign-login"]');

      await login.trigger('focus');
      await flushPromises();
      // Autocompletion is a convenience: its failure is not an error of the panel.
      expect(banner(wrapper).exists()).toBe(false);
      await login.trigger('focus');
      await flushPromises();

      expect(reads).toBe(2);
      expect(wrapper.findAll('[data-testid="assign-candidate"]')).toHaveLength(1);
    });

    it('assigns a typed login, assigns me, and unassigns', async () => {
      const bodies: unknown[] = [];
      const { wrapper } = mountPanel(
        { task: makeTask(), me: 'alice' },
        { [`POST ${TASK_URL}/assign`]: route(bodies) },
      );

      await wrapper.get('[data-testid="assign-login"]').setValue('  bob ');
      await wrapper.get('[data-testid="assign-form"]').trigger('submit');
      await flushPromises();
      expect(wrapper.get('[data-testid="assignee-login"]').text()).toBe('bob');

      await wrapper.get('[data-testid="assign-me"]').trigger('click');
      await flushPromises();
      expect(wrapper.get('[data-testid="assignee-login"]').text()).toBe('alice');
      expect(wrapper.find('[data-testid="assign-me"]').exists()).toBe(false);

      await wrapper.get('[data-testid="unassign"]').trigger('click');
      await flushPromises();
      expect(wrapper.get('[data-testid="assignee"]').text()).toBe('Unassigned');

      expect(bodies).toEqual([{ login: 'bob' }, { login: 'alice' }, { login: null }]);
    });

    it('puts the assignee back when the forge refuses it', async () => {
      const { wrapper } = mountPanel(
        { task: makeTask({ assignee: user('carol') }), me: 'alice' },
        { [`POST ${TASK_URL}/assign`]: () => refusal('invalid-assignee', 'No user zed.') },
      );

      await wrapper.get('[data-testid="assign-login"]').setValue('zed');
      await wrapper.get('[data-testid="assign-form"]').trigger('submit');
      await flushPromises();

      expect(wrapper.get('[data-testid="assignee-login"]').text()).toBe('carol');
      expect(state(wrapper, 'assignee-status')).toBe('failed');
      expect(banner(wrapper).text()).toContain('No user zed.');
    });
  });

  describe('approvals', () => {
    it('shows the count, the valid and stale approvers and why the task is not Ready', () => {
      const { wrapper } = mountPanel({ task: makeTask(), me: null });

      expect(wrapper.get('[data-testid="approvals-count"]').text()).toBe('1 / 2');
      expect(wrapper.findAll('[data-testid="approver-valid"]')).toHaveLength(1);
      expect(wrapper.get('[data-testid="approver-stale"]').text()).toContain('dave');
      expect(wrapper.find('[data-testid="stale-explanation"]').exists()).toBe(true);
      expect(wrapper.get('[data-testid="ready-reasons"]').text()).toBe(
        '1 of 2 required approvals.',
      );
      expect(wrapper.get('[data-testid="approvals-source"]').text()).toBe(
        'bugfix requires 2 approvals in the .kanbai.yaml of acme/api.',
      );
    });

    it('shows a dash for a type without an approval rule', () => {
      const task = makeTask({ approvals: { valid: 0, stale: 0, required: null, validBy: [] } });
      const { wrapper } = mountPanel({ task, me: null });

      expect(wrapper.get('[data-testid="approvals-count"]').text()).toBe('0 / -');
      expect(wrapper.find('[data-testid="approvals-source"]').exists()).toBe(false);
    });

    it('offers to withdraw a valid 👍 of the current user, whatever the case, and to approve over a stale one', () => {
      expect(
        mountPanel({ task: makeTask(), me: 'Carol' })
          .wrapper.find('[data-testid="withdraw-approval"]')
          .exists(),
      ).toBe(true);
      expect(
        mountPanel({ task: makeTask(), me: 'dave' })
          .wrapper.find('[data-testid="approve"]')
          .exists(),
      ).toBe(true);
    });

    it('approves once while the write runs, and emits the task read back', async () => {
      const write = held();
      const { wrapper, api } = mountPanel(
        { task: makeTask(), me: 'alice' },
        { [`POST ${TASK_URL}/approval`]: write.route },
      );

      await wrapper.get('[data-testid="approve"]').trigger('click');
      expect(wrapper.get('[data-testid="approve"]').attributes('disabled')).toBeDefined();
      await wrapper.get('[data-testid="approve"]').trigger('click');

      write.answer(Response.json({ task: makeTask(), warnings: [] }));
      await flushPromises();
      expect(api.requests).toEqual([`POST ${TASK_URL}/approval`]);
      expect(wrapper.emitted('updated')).toHaveLength(1);
      expect(wrapper.get('[data-testid="approve"]').attributes('disabled')).toBeUndefined();
    });

    it('withdraws, reads the approvals again, and shows a refusal', async () => {
      const { wrapper, api } = mountPanel(
        { task: makeTask(), me: 'carol' },
        {
          [`DELETE ${TASK_URL}/approval`]: () => refusal('forbidden', 'Not yours.'),
          [`POST ${TASK_URL}/refresh`]: () => Response.json({ task: makeTask(), warnings: [] }),
        },
      );

      await wrapper.get('[data-testid="withdraw-approval"]').trigger('click');
      await flushPromises();
      expect(banner(wrapper).text()).toContain('Not yours.');

      await wrapper.get('[data-testid="approvals-refresh"]').trigger('click');
      await flushPromises();
      expect(banner(wrapper).exists()).toBe(false);
      expect(api.requests).toEqual([`DELETE ${TASK_URL}/approval`, `POST ${TASK_URL}/refresh`]);
      expect(wrapper.emitted('updated')).toHaveLength(1);
    });
  });
});
