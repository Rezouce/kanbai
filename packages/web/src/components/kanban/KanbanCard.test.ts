import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import type { ApiError } from '../../api.js';
import { createAppRouter } from '../../router.js';
import { fakeApi, type FakeRoutes } from '../../testing/fake-api.js';
import KanbanCard from './KanbanCard.vue';
import type { KanbanItem } from './kanban.js';

const REPO = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
const TASK_URL = '/api/tasks/github.com/acme/api/12';

const alice = { login: 'alice', name: 'Alice Martin', avatarUrl: 'https://avatars.example/alice' };

function item(overrides: Partial<KanbanItem> = {}): KanbanItem {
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
    priority: 'normal',
    estimate: 3,
    assignee: null,
    milestone: 'Sprint 12',
    ready: false,
    readyReasons: [],
    approvals: { valid: 0, stale: 0, required: 2, validBy: [] },
    anomalies: [],
    planned: true,
    ...overrides,
  };
}

const written = () => Response.json({ task: item(), warnings: [] });

function refusal(code: string, message: string) {
  return Response.json({ error: { code, message } }, { status: 409 });
}

/** A route that holds its answer until the test gives it. */
function held() {
  let give: (response: Response) => void = () => undefined;
  const route = () => new Promise<Response>((resolve) => (give = resolve));
  return { route, answer: (response: Response) => give(response) };
}

async function mountCard(props: { item: KanbanItem; pending?: boolean }, routes: FakeRoutes = {}) {
  const api = fakeApi(routes);
  const router = createAppRouter(createMemoryHistory());
  await router.push('/kanban');
  const wrapper = mount(KanbanCard, {
    props,
    global: { plugins: [router], provide: api.provide },
    attachTo: document.body,
  });
  await flushPromises();
  return { wrapper, api, router };
}

const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]');
const inDialog = <E extends HTMLElement = HTMLElement>(testId: string) =>
  dialog()?.querySelector<E>(`[data-testid="${testId}"]`) ?? null;

async function typeReason(value: string) {
  const field = inDialog<HTMLInputElement>('block-reason');
  if (field === null) throw new Error('No reason field.');
  field.value = value;
  field.dispatchEvent(new Event('input'));
  await flushPromises();
}

afterEach(() => {
  document.body.innerHTML = '';
});

describe('KanbanCard', () => {
  it('shows the repository, number, title, type, estimate, assignee and badges', async () => {
    const { wrapper } = await mountCard({
      item: item({ status: 'in-progress', assignee: alice, paused: true, planned: false }),
    });

    expect(wrapper.get('[data-testid="card-repo"]').text()).toBe('github.com/acme/api');
    expect(wrapper.get('[data-testid="card-number"]').text()).toBe('#12');
    expect(wrapper.get('[data-testid="card-title"]').text()).toBe('Fix the login');
    expect(wrapper.get('[data-testid="card-title"]').attributes('href')).toBe(
      '/tasks/acme/api%2312',
    );
    expect(wrapper.get('[data-testid="card-type"]').text()).toBe('bugfix');
    expect(wrapper.get('[data-testid="card-estimate"]').text()).toBe('3 pts');
    expect(wrapper.get('[data-testid="card-assignee"]').attributes('data-login')).toBe('alice');
    expect(wrapper.find('[data-testid="card-paused"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="card-not-planned"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="card-abandoned"]').exists()).toBe(false);
  });

  it('says one point, no estimate and no type in their own words', async () => {
    const one = await mountCard({ item: item({ estimate: 1 }) });
    expect(one.wrapper.get('[data-testid="card-estimate"]').text()).toBe('1 pt');

    const none = await mountCard({ item: item({ estimate: null, type: null }) });
    expect(none.wrapper.get('[data-testid="card-estimate"]').text()).toBe('-');
    expect(none.wrapper.get('[data-testid="card-type"]').text()).toBe('No type');
  });

  it('tells the state of an open task with its band, and none on a closed one', async () => {
    const blocked = await mountCard({ item: item({ blocked: true }) });
    expect(blocked.wrapper.attributes('data-state')).toBe('blocked');
    expect(blocked.wrapper.get('[data-testid="card-state"]').classes()).toContain('bg-danger');

    const ready = await mountCard({ item: item({ ready: true }) });
    expect(ready.wrapper.get('[data-testid="card-state"]').classes()).toContain('bg-success');
    expect(ready.wrapper.get('[data-testid="card-state-label"]').text()).not.toBe('');

    const done = await mountCard({ item: item({ status: 'done' }) });
    expect(done.wrapper.find('[data-testid="card-state"]').exists()).toBe(false);
  });

  it('offers the other columns in its Move to menu and emits the one chosen', async () => {
    const { wrapper } = await mountCard({ item: item({ status: 'in-progress' }) });
    const menu = wrapper.get<HTMLSelectElement>('[data-testid="card-move"]');

    expect(menu.findAll('option:not([disabled])').map((option) => option.text())).toEqual([
      'To do',
      'Done',
    ]);
    await menu.setValue('done');

    expect(wrapper.emitted('move')).toEqual([['acme/api#12', 'done']]);
    // The menu shows its prompt again: the board moves the card.
    expect(menu.element.value).toBe('');
  });

  it('can be dragged while open, and carries its reference', async () => {
    const { wrapper } = await mountCard({ item: item() });
    const data: Record<string, string> = {};
    const dataTransfer = {
      setData: (type: string, value: string) => (data[type] = value),
      effectAllowed: '',
    };

    expect(wrapper.attributes('draggable')).toBe('true');
    await wrapper.trigger('dragstart', { dataTransfer });

    expect(data).toEqual({ 'text/plain': 'acme/api#12' });
    expect(dataTransfer.effectAllowed).toBe('move');
  });

  it('offers no move, no drag and no Block on a closed task', async () => {
    const { wrapper } = await mountCard({ item: item({ status: 'abandoned' }) });

    expect(wrapper.attributes('draggable')).toBe('false');
    expect(wrapper.find('[data-testid="card-move"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="card-block"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="card-abandoned"]').exists()).toBe(true);
  });

  it('locks its controls and shows a spinner while the board writes its move', async () => {
    const { wrapper } = await mountCard({ item: item(), pending: true });

    expect(wrapper.attributes('aria-busy')).toBe('true');
    expect(wrapper.attributes('draggable')).toBe('false');
    expect(wrapper.get('[data-testid="card-status"]').attributes('data-state')).toBe('saving');
    expect(wrapper.get('[data-testid="card-move"]').attributes('disabled')).toBeDefined();
    expect(wrapper.get('[data-testid="card-block"]').attributes('disabled')).toBeDefined();

    await wrapper.setProps({ pending: false });
    expect(wrapper.attributes('aria-busy')).toBe('false');
    expect(wrapper.get('[data-testid="card-status"]').attributes('data-state')).toBe('idle');
  });

  it('opens the task on a click on the card, but not on a click on a control', async () => {
    const { wrapper, router } = await mountCard({ item: item() });

    await wrapper.get('[data-testid="card-move"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.fullPath).toBe('/kanban');

    await wrapper.get('[data-testid="card-number"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.fullPath).toBe('/tasks/acme/api%2312');
  });

  describe('Unblock', () => {
    it('unblocks once while the write runs, busy meanwhile, then emits updated', async () => {
      const write = held();
      const { wrapper, api } = await mountCard(
        { item: item({ blocked: true }) },
        { [`POST ${TASK_URL}/unblock`]: write.route },
      );
      const button = wrapper.get('[data-testid="card-unblock"]');

      await button.trigger('click');
      expect(wrapper.attributes('aria-busy')).toBe('true');
      expect(button.attributes('disabled')).toBeDefined();
      expect(wrapper.get('[data-testid="card-move"]').attributes('disabled')).toBeDefined();
      await button.trigger('click');

      write.answer(written());
      await flushPromises();
      expect(api.requests).toEqual([`POST ${TASK_URL}/unblock`]);
      expect(wrapper.emitted('updated')).toEqual([['acme/api#12']]);
      expect(wrapper.attributes('aria-busy')).toBe('false');
    });

    it('emits failed with the refusal', async () => {
      const { wrapper } = await mountCard(
        { item: item({ blocked: true }) },
        { [`POST ${TASK_URL}/unblock`]: () => refusal('not-blocked', 'Not blocked.') },
      );

      await wrapper.get('[data-testid="card-unblock"]').trigger('click');
      await flushPromises();

      const failed = wrapper.emitted<[string, ApiError]>('failed');
      expect(failed?.map(([ref, error]) => [ref, error.code])).toEqual([
        ['acme/api#12', 'not-blocked'],
      ]);
      expect(wrapper.emitted('updated')).toBeUndefined();
    });
  });

  describe('Block', () => {
    it('asks for a reason, sends it, closes and emits updated', async () => {
      const bodies: unknown[] = [];
      const { wrapper } = await mountCard(
        { item: item() },
        {
          [`POST ${TASK_URL}/block`]: async (request) => {
            bodies.push(await request.json());
            return written();
          },
        },
      );

      await wrapper.get('[data-testid="card-block"]').trigger('click');
      await flushPromises();
      expect(dialog()?.textContent).toContain('Block acme/api#12?');
      expect(inDialog<HTMLButtonElement>('block-confirm')?.disabled).toBe(true);
      await typeReason('Waiting for the API keys');
      inDialog('block-confirm')?.click();
      await flushPromises();

      expect(bodies).toEqual([{ reason: 'Waiting for the API keys' }]);
      expect(dialog()).toBeNull();
      expect(wrapper.emitted('updated')).toEqual([['acme/api#12']]);
    });

    it('sends nothing for a blank reason, even on Enter', async () => {
      const { wrapper, api } = await mountCard({ item: item() });

      await wrapper.get('[data-testid="card-block"]').trigger('click');
      await flushPromises();
      await typeReason('   ');
      dialog()?.querySelector('form')?.dispatchEvent(new Event('submit'));
      await flushPromises();

      expect(api.requests).toEqual([]);
      expect(dialog()).not.toBeNull();
    });

    it('sends one request when Enter is pressed again while it runs', async () => {
      const write = held();
      const { wrapper, api } = await mountCard(
        { item: item() },
        { [`POST ${TASK_URL}/block`]: write.route },
      );

      await wrapper.get('[data-testid="card-block"]').trigger('click');
      await flushPromises();
      await typeReason('Waiting');
      const form = dialog()?.querySelector('form');
      form?.dispatchEvent(new Event('submit'));
      await flushPromises();
      expect(inDialog<HTMLButtonElement>('block-cancel')?.disabled).toBe(true);
      form?.dispatchEvent(new Event('submit'));
      await flushPromises();

      write.answer(written());
      await flushPromises();
      expect(api.requests).toEqual([`POST ${TASK_URL}/block`]);
      expect(wrapper.emitted('updated')).toHaveLength(1);
    });

    it('keeps a refusal in the dialog, and emits failed once it is closed', async () => {
      const { wrapper } = await mountCard(
        { item: item() },
        { [`POST ${TASK_URL}/block`]: () => refusal('already-closed', 'The issue is closed.') },
      );

      await wrapper.get('[data-testid="card-block"]').trigger('click');
      await flushPromises();
      await typeReason('Waiting');
      inDialog('block-confirm')?.click();
      await flushPromises();

      expect(dialog()?.textContent).toContain('The issue is closed.');
      expect(wrapper.emitted('failed')).toBeUndefined();
      inDialog('block-cancel')?.click();
      await flushPromises();

      expect(dialog()).toBeNull();
      const failed = wrapper.emitted<[string, ApiError]>('failed');
      expect(failed?.map(([ref, error]) => [ref, error.code])).toEqual([
        ['acme/api#12', 'already-closed'],
      ]);
    });

    it('emits nothing when cancelled without a refusal, and starts empty again', async () => {
      const { wrapper } = await mountCard({ item: item() });

      await wrapper.get('[data-testid="card-block"]').trigger('click');
      await flushPromises();
      await typeReason('Waiting');
      inDialog('block-cancel')?.click();
      await flushPromises();
      expect(wrapper.emitted('failed')).toBeUndefined();

      await wrapper.get('[data-testid="card-block"]').trigger('click');
      await flushPromises();
      expect(inDialog<HTMLInputElement>('block-reason')?.value).toBe('');
    });
  });
});
