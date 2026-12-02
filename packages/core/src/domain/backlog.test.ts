import { describe, expect, it } from 'vitest';
import {
  BACKLOG_SORTS,
  backlogComparator,
  compareBacklog,
  type BacklogSort,
  type BacklogSortFields,
  type BacklogSortKey,
} from './backlog.js';

describe('compareBacklog', () => {
  it('sorts by priority, then creation date oldest first, then number', () => {
    const tasks: BacklogSortKey[] = [
      { number: 1, priority: 'low', createdAt: '2026-01-01T00:00:00Z' },
      { number: 2, priority: 'normal', createdAt: '2026-03-01T00:00:00Z' },
      { number: 3, priority: 'critical', createdAt: '2026-05-01T00:00:00Z' },
      { number: 4, priority: 'normal', createdAt: '2026-02-01T00:00:00Z' },
      { number: 5, priority: 'high', createdAt: '2026-04-01T00:00:00Z' },
      { number: 6, priority: 'critical', createdAt: '2026-04-30T23:59:59Z' },
      { number: 7, priority: 'normal', createdAt: '2026-02-01T00:00:00Z' },
      // Same instant written with an offset: compared as a date, not as text.
      { number: 8, priority: 'high', createdAt: '2026-04-01T01:00:00+02:00' },
    ];
    expect(tasks.toSorted(compareBacklog).map((task) => task.number)).toEqual([
      6, 3, 8, 5, 4, 7, 2, 1,
    ]);
  });

  it('is zero for the same task', () => {
    const task: BacklogSortKey = { number: 1, priority: 'high', createdAt: '2026-01-01T00:00:00Z' };
    expect(compareBacklog(task, task)).toBe(0);
  });
});

describe('backlogComparator', () => {
  const tasks: BacklogSortFields[] = [
    {
      number: 1,
      priority: 'low',
      createdAt: '2026-01-01T00:00:00Z',
      updatedAt: '2026-06-01T00:00:00Z',
    },
    {
      number: 2,
      priority: 'critical',
      createdAt: '2026-03-01T00:00:00Z',
      updatedAt: '2026-04-01T00:00:00Z',
    },
    {
      number: 3,
      priority: 'normal',
      createdAt: '2026-02-01T00:00:00Z',
      updatedAt: '2026-08-01T00:00:00Z',
    },
    // Same creation and update dates as 3, higher priority: first among the two in every order.
    {
      number: 4,
      priority: 'high',
      createdAt: '2026-02-01T00:00:00Z',
      updatedAt: '2026-08-01T00:00:00Z',
    },
  ];
  const order = (sort: BacklogSort) =>
    tasks.toSorted(backlogComparator(sort)).map((task) => task.number);

  it('keeps the backlog order for priority', () => {
    expect(order('priority')).toEqual([2, 4, 3, 1]);
  });

  it('sorts on the creation date, ties in backlog order', () => {
    expect(order('newest')).toEqual([2, 4, 3, 1]);
    expect(order('oldest')).toEqual([1, 4, 3, 2]);
  });

  it('sorts on the date of the last change, ties in backlog order', () => {
    expect(order('recently-updated')).toEqual([4, 3, 1, 2]);
    expect(order('least-recently-updated')).toEqual([2, 1, 4, 3]);
  });

  it('has a comparison for every sort', () => {
    for (const sort of BACKLOG_SORTS) expect(typeof backlogComparator(sort)).toBe('function');
  });
});
