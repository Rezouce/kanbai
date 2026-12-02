import { PRIORITIES, type Priority } from './types.js';

/** What the backlog order reads from a task. `createdAt` is an ISO 8601 timestamp. */
export interface BacklogSortKey {
  readonly priority: Priority;
  readonly createdAt: string;
  readonly number: number;
}

/** Backlog order: priority critical → low, then creation date oldest first, then issue number. */
export function compareBacklog(a: BacklogSortKey, b: BacklogSortKey): number {
  return (
    PRIORITIES.indexOf(a.priority) - PRIORITIES.indexOf(b.priority) ||
    Date.parse(a.createdAt) - Date.parse(b.createdAt) ||
    a.number - b.number
  );
}

/**
 * Orders the backlog can be listed in. `priority` is the backlog order (`compareBacklog`); the
 * others sort on a date, then fall back to the backlog order.
 */
export const BACKLOG_SORTS = [
  'priority',
  'newest',
  'oldest',
  'recently-updated',
  'least-recently-updated',
] as const;

export type BacklogSort = (typeof BACKLOG_SORTS)[number];

/** What the backlog sorts read from a task. */
export interface BacklogSortFields extends BacklogSortKey {
  readonly updatedAt: string;
}

/**
 * The comparison of a backlog sort: `newest` and `oldest` on the creation date, the
 * `…-updated` ones on the date of the last change, ties in backlog order.
 */
export function backlogComparator(
  sort: BacklogSort,
): (a: BacklogSortFields, b: BacklogSortFields) => number {
  const by =
    (date: (task: BacklogSortFields) => string, direction: 1 | -1) =>
    (a: BacklogSortFields, b: BacklogSortFields) =>
      direction * (Date.parse(date(a)) - Date.parse(date(b))) || compareBacklog(a, b);
  switch (sort) {
    case 'priority':
      return compareBacklog;
    case 'newest':
      return by((task) => task.createdAt, -1);
    case 'oldest':
      return by((task) => task.createdAt, 1);
    case 'recently-updated':
      return by((task) => task.updatedAt, -1);
    case 'least-recently-updated':
      return by((task) => task.updatedAt, 1);
  }
}
