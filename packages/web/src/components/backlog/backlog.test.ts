import { describe, expect, it } from 'vitest';
import {
  compareItems,
  rowState,
  sortFromQuery,
  sortToQuery,
  withTask,
  type BacklogItem,
  type BacklogSort,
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
  const item = (number: number, priority: string, createdAt: string, updatedAt: string) =>
    ({ ref: `acme/api#${String(number)}`, number, priority, createdAt, updatedAt }) as BacklogItem;
  const items = [
    item(1, 'low', '2026-01-01T00:00:00Z', '2026-06-01T00:00:00Z'),
    item(2, 'critical', '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z'),
    item(3, 'normal', '2026-02-01T00:00:00Z', '2026-08-01T00:00:00Z'),
    item(4, 'high', '2026-02-01T00:00:00Z', '2026-08-01T00:00:00Z'),
  ];
  const order = (sort: BacklogSort) => items.toSorted(compareItems(sort)).map((i) => i.number);

  it('sorts like the server: a date, ties in backlog order', () => {
    expect(order('priority')).toEqual([2, 4, 3, 1]);
    expect(order('newest')).toEqual([2, 4, 3, 1]);
    expect(order('oldest')).toEqual([1, 4, 3, 2]);
    expect(order('recently-updated')).toEqual([4, 3, 1, 2]);
    expect(order('least-recently-updated')).toEqual([2, 1, 4, 3]);
  });

  it('puts a created task at its place in the order shown', () => {
    const created = item(5, 'low', '2026-12-01T00:00:00Z', '2026-12-01T00:00:00Z');
    const newest = withTask(items.toSorted(compareItems('newest')), created, 'newest');
    expect(newest.map((i) => i.number)).toEqual([5, 2, 4, 3, 1]);
    const byPriority = withTask(items.toSorted(compareItems('priority')), created);
    expect(byPriority.map((i) => i.number)).toEqual([2, 4, 3, 1, 5]);
  });

  it('reads the sort from the URL query, the default one left out', () => {
    expect(sortFromQuery({ sort: 'oldest' })).toBe('oldest');
    expect(sortFromQuery({ sort: ['newest', 'oldest'] })).toBe('oldest');
    expect(sortFromQuery({ sort: 'title' })).toBe('priority');
    expect(sortFromQuery({})).toBe('priority');
    expect(sortToQuery('priority')).toEqual({});
    expect(sortToQuery('newest')).toEqual({ sort: 'newest' });
  });
});
