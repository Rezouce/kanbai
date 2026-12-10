import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '../../router.js';
import { fakeApi } from '../../testing/fake-api.js';
import KanbanCard from './KanbanCard.vue';
import type { KanbanItem } from './kanban.js';

const REPO = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;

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
    nextSprintTeams: [],
    nextSprint: false,
    missingStoryPoints: false,
    priority: 'normal',
    estimate: 3,
    assignee: null,
    milestone: 'Sprint 12',
    ready: false,
    readyReasons: [],
    anomalies: [],
    planned: true,
    ...overrides,
  };
}

async function mountCard(props: { item: KanbanItem; pending?: boolean }) {
  const api = fakeApi({});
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

  it('offers no drag on a closed task', async () => {
    const { wrapper } = await mountCard({ item: item({ status: 'abandoned' }) });

    expect(wrapper.attributes('draggable')).toBe('false');
    expect(wrapper.find('[data-testid="card-abandoned"]').exists()).toBe(true);
  });

  it('cannot be dragged and shows a spinner while the board writes its move', async () => {
    const { wrapper } = await mountCard({ item: item(), pending: true });

    expect(wrapper.attributes('aria-busy')).toBe('true');
    expect(wrapper.attributes('draggable')).toBe('false');
    expect(wrapper.get('[data-testid="card-status"]').attributes('data-state')).toBe('saving');

    await wrapper.setProps({ pending: false });
    expect(wrapper.attributes('aria-busy')).toBe('false');
    expect(wrapper.get('[data-testid="card-status"]').attributes('data-state')).toBe('idle');
  });

  it('has no Move to menu and no Block or Unblock button, blocked or not', async () => {
    for (const status of ['todo', 'in-progress'] as const) {
      for (const blocked of [false, true]) {
        const { wrapper } = await mountCard({ item: item({ status, blocked }) });
        expect(wrapper.find('select').exists()).toBe(false);
        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).not.toMatch(/Move to|\bBlock\b|\bUnblock\b/);
      }
    }
  });

  it('links its repository and number to the issue on the forge, in a new tab', async () => {
    const { wrapper } = await mountCard({ item: item() });
    const link = wrapper.get('[data-testid="card-forge-link"]');

    expect(link.attributes('href')).toBe('https://github.com/acme/api/issues/12');
    expect(link.attributes('target')).toBe('_blank');
    expect(link.attributes('rel')).toBe('noopener noreferrer');
    expect(link.attributes('title')).toBe('Open on GitHub');
    expect(link.attributes('aria-label')).toBe('github.com/acme/api #12, Open on GitHub (new tab)');
    expect(link.attributes('draggable')).toBe('false');
    expect(link.classes()).toContain('text-accent-text');
    expect(link.findAll('svg').map((icon) => icon.attributes('data-icon'))).toEqual([
      'github',
      'external',
    ]);
    expect(link.text()).toBe('github.com/acme/api #12');
  });

  it('opens the forge, not the task, on a click on its link', async () => {
    const { wrapper, router } = await mountCard({ item: item() });

    await wrapper.get('[data-testid="card-number"]').trigger('click');
    await flushPromises();

    expect(router.currentRoute.value.fullPath).toBe('/kanban');
  });

  it('names GitLab in the title of the link of a GitLab issue', async () => {
    const { wrapper } = await mountCard({
      item: item({
        repo: { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/web' },
        url: 'https://gitlab.example.com/group/web/-/issues/12',
      }),
    });
    const link = wrapper.get('[data-testid="card-forge-link"]');

    expect(link.attributes('href')).toBe('https://gitlab.example.com/group/web/-/issues/12');
    expect(link.attributes('title')).toBe('Open on GitLab');
    expect(link.findAll('svg').map((icon) => icon.attributes('data-icon'))).toEqual([
      'gitlab',
      'external',
    ]);
  });

  it('opens the task on a click on the card', async () => {
    const { wrapper, router } = await mountCard({ item: item() });

    await wrapper.get('[data-testid="card-estimate"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.fullPath).toBe('/tasks/acme/api%2312');
  });
});
