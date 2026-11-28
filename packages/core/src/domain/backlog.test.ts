import { describe, expect, it } from 'vitest';
import { compareBacklog, type BacklogSortKey } from './backlog.js';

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
