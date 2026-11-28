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
