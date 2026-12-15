import { describe, expect, it } from 'vitest';
import { sprintActions, withoutActiveSprint } from './sprint-actions.js';

const item = (overrides: Partial<Parameters<typeof sprintActions>[0]> = {}) => ({
  ref: 'acme/api#12',
  milestone: null,
  otherSprint: null,
  missingStoryPoints: false,
  nextSprint: false,
  ...overrides,
});

const keys = (actions: ReturnType<typeof sprintActions>) =>
  actions.map((action) => [action.key, action.disabledReason !== null]);

describe('sprintActions', () => {
  it('offers the active and the next sprint to a task in neither', () => {
    expect(keys(sprintActions(item(), 'Sprint 4'))).toEqual([
      ['add-active', false],
      ['add-next', false],
    ]);
  });

  it('only offers the next sprint without an active sprint', () => {
    expect(keys(sprintActions(item(), null))).toEqual([['add-next', false]]);
    expect(keys(sprintActions(item({ nextSprint: true }), null))).toEqual([['remove-next', false]]);
  });

  it('offers to take a task out of the active sprint, and not to queue it', () => {
    const actions = sprintActions(item({ milestone: 'Sprint 4 · api' }), 'Sprint 4 · api');
    expect(keys(actions)).toEqual([['remove-active', false]]);
    expect(actions[0]).toMatchObject({
      label: 'Remove from Sprint 4 · api',
      title: 'Remove acme/api#12 from Sprint 4 · api?',
    });
  });

  it('treats a milestone of another sprint as not in the active one', () => {
    expect(keys(sprintActions(item({ milestone: 'Sprint 3' }), 'Sprint 4'))).toEqual([
      ['add-active', false],
      ['add-next', false],
    ]);
  });

  it('disables what the server would refuse, with the reason', () => {
    const other = sprintActions(item({ otherSprint: 'Sprint 7 · web' }), 'Sprint 4');
    expect(keys(other)).toEqual([
      ['add-active', true],
      ['add-next', true],
    ]);
    expect(other[0]?.disabledReason).toContain('Sprint 7 · web');
    const unestimated = sprintActions(item({ missingStoryPoints: true }), 'Sprint 4');
    expect(keys(unestimated)).toEqual([
      ['add-active', true],
      ['add-next', false],
    ]);
  });
});

describe('withoutActiveSprint', () => {
  const tasks = [
    item({ ref: 'acme/api#1', milestone: 'Sprint 4 · api' }),
    item({ ref: 'acme/api#2', milestone: 'Sprint 4' }),
    item({ ref: 'acme/api#3' }),
  ];

  it('leaves out the tasks of the active sprint only, and counts them', () => {
    const kept = withoutActiveSprint(tasks, 'Sprint 4 · api');
    expect(kept.items.map((task) => task.ref)).toEqual(['acme/api#2', 'acme/api#3']);
    expect(kept.hidden).toBe(1);
  });

  it('keeps every task when no sprint is active', () => {
    expect(withoutActiveSprint(tasks, null)).toEqual({ items: tasks, hidden: 0 });
  });
});
