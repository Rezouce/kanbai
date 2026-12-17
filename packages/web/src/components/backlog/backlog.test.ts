import { describe, expect, it } from 'vitest';
import {
  rowState,
  sortFromQuery,
  sortToQuery,
  sprintTasksFromQuery,
  sprintTasksToQuery,
} from './backlog.js';

const ATTENTION = [{ code: 'missing-dod' as const, message: 'No Definition of Done.' }];
const base = {
  blocked: false,
  paused: false,
  anomalies: [],
  status: 'todo' as const,
  ready: false,
  readyReasons: [],
};

describe('rowState', () => {
  it.each([
    [{ ...base, blocked: true, anomalies: ATTENTION, status: 'in-progress' as const }, 'blocked'],
    [{ ...base, anomalies: ATTENTION, status: 'in-progress' as const, ready: true }, 'attention'],
    [{ ...base, status: 'in-progress' as const, ready: true }, 'in-progress'],
    [{ ...base, ready: true }, 'ready'],
    [{ ...base, status: 'done' as const }, 'none'],
    // To do and not Ready: it needs attention too.
    [base, 'attention'],
  ])('shows the most urgent state: %o is %s', (item, state) => {
    expect(rowState(item).state).toBe(state);
  });

  it('names every state that applies, the anomalies included', () => {
    expect(
      rowState({ ...base, blocked: true, anomalies: ATTENTION, status: 'in-progress' }).label,
    ).toBe('Blocked · Needs attention: No Definition of Done. · In progress');
    expect(rowState(base).label).toBe('To do');
  });

  it('says a missing team once, though it is an anomaly and a reason not to be Ready', () => {
    const message = 'The issue has no team:* label.';
    expect(
      rowState({
        ...base,
        anomalies: [{ code: 'missing-team', message }],
        readyReasons: [{ code: 'missing-team', message }],
      }).label,
    ).toBe(`Needs attention: ${message}`);
  });
});

describe('backlog sorts', () => {
  it('reads the sort from the URL query, the default one left out', () => {
    expect(sortFromQuery({ sort: 'oldest' })).toBe('oldest');
    expect(sortFromQuery({ sort: ['newest', 'oldest'] })).toBe('oldest');
    expect(sortFromQuery({ sort: 'title' })).toBe('priority');
    expect(sortFromQuery({})).toBe('priority');
    expect(sortToQuery('priority')).toEqual({});
    expect(sortToQuery('newest')).toEqual({ sort: 'newest' });
  });
});

describe('sprint tasks in the URL', () => {
  it('hides the tasks of the active sprint unless the query shows them', () => {
    expect(sprintTasksFromQuery({})).toBe('hidden');
    expect(sprintTasksFromQuery({ sprintTasks: 'shown' })).toBe('shown');
    expect(sprintTasksFromQuery({ sprintTasks: ['shown', 'hidden'] })).toBe('hidden');
    expect(sprintTasksFromQuery({ sprintTasks: 'yes' })).toBe('hidden');
  });

  it('keeps the default out of the URL', () => {
    expect(sprintTasksToQuery('hidden')).toEqual({});
    expect(sprintTasksToQuery('shown')).toEqual({ sprintTasks: 'shown' });
  });
});
