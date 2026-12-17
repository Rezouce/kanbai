import {
  MAX_QUEUE_LENGTH,
  type RoomSnapshot,
  type TaskSummary,
} from '@kanbai/poker-server/protocol';
import { flushPromises, mount } from '@vue/test-utils';
import { ref } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { provideRoom, type RoomStore } from '../room.js';
import SidePanel from './SidePanel.vue';

const ROOM: RoomSnapshot = {
  open: true,
  name: 'Refinement',
  phase: 'voting',
  round: 4,
  autoReveal: true,
  task: null,
  players: [],
  decisions: [],
  decisionCount: 0,
  queueVersion: 0,
  timerEndsAt: null,
};

function task(number: number): TaskSummary {
  return {
    ref: `acme/api#${String(number)}`,
    host: 'github.com',
    path: 'acme/api',
    number,
    title: `Task ${String(number)}`,
    url: `https://github.com/acme/api/issues/${String(number)}`,
    type: 'feature',
    priority: 'normal',
    estimate: null,
    missingStoryPoints: true,
  };
}

function mountPanel(
  snapshot: RoomSnapshot = ROOM,
  options: { queue?: TaskSummary[]; backlog?: TaskSummary[] } = {},
) {
  const isHost = ref(true);
  const host = vi.fn(() => Promise.resolve({ tasks: options.backlog ?? [] }));
  const room = {
    snapshot: ref(snapshot),
    queue: ref(options.queue ?? []),
    details: ref(null),
    isHost,
    host,
    copyTeamLink: vi.fn(),
  } as unknown as RoomStore;
  const panel = mount(SidePanel, {
    attachTo: document.body,
    global: { plugins: [{ install: (app) => provideRoom(app, room) }] },
  });
  return { panel, isHost, host };
}

afterEach(() => {
  document.body.innerHTML = '';
});

describe('SidePanel', () => {
  it('shows each saved estimate to the right of its issue in Done', async () => {
    const task = {
      ref: 'acme/api#12',
      host: 'github.com',
      path: 'acme/api',
      number: 12,
      title: 'Export invoices',
      url: 'https://github.com/acme/api/issues/12',
      type: 'feature',
      priority: 'normal',
      estimate: 5,
      missingStoryPoints: false,
    };
    const { panel } = mountPanel({
      ...ROOM,
      decisions: [
        { task, points: 0, at: '2026-12-17T10:01:00Z' },
        { task, points: 0.5, at: '2026-12-17T10:00:00Z' },
      ],
      decisionCount: 2,
    });

    const done = panel.findAll('nav button').find((button) => button.text() === 'Done · 2');
    await done?.trigger('click');

    expect(panel.findAll('li a + span').map((badge) => badge.text())).toEqual(['0 SP', '½ SP']);
  });

  it('closes the backlog when the facilitation ends', async () => {
    const { panel, isHost } = mountPanel();
    await flushPromises();
    const backlog = panel.findAll('nav button').find((button) => button.text() === 'Backlog');
    await backlog?.trigger('click');
    await flushPromises();
    expect(panel.find('input[placeholder="Filter"]').exists()).toBe(true);

    isHost.value = false;
    await flushPromises();

    expect(panel.findAll('nav button').map((button) => button.text())).not.toContain('Backlog');
    expect(panel.find('input[placeholder="Filter"]').exists()).toBe(false);
  });

  it('sends the round with Skip task', async () => {
    const { panel, host } = mountPanel();

    await panel
      .findAll('button')
      .find((button) => button.text() === 'Skip task')
      ?.trigger('click');

    expect(host).toHaveBeenCalledWith('POST', 'next', { round: 4 });
  });

  it('queues only what the facilitator queue still has room for', async () => {
    const queued = Array.from({ length: MAX_QUEUE_LENGTH - 1 }, (_, i) => task(i + 1));
    const backlog = [task(1), task(MAX_QUEUE_LENGTH), task(MAX_QUEUE_LENGTH + 1)];
    const { panel, host } = mountPanel(ROOM, { queue: queued, backlog });
    await flushPromises();

    expect(panel.findAll('nav button').map((button) => button.text())).toContain(
      `Queue · ${String(MAX_QUEUE_LENGTH - 1)}`,
    );
    await panel
      .findAll('nav button')
      .find((button) => button.text() === 'Backlog')
      ?.trigger('click');
    const queue = panel.findAll('button').find((button) => button.text() === 'Queue first 1');
    await queue?.trigger('click');

    expect(host).toHaveBeenCalledWith('POST', 'queue', { tasks: [task(MAX_QUEUE_LENGTH)] });
  });
});
