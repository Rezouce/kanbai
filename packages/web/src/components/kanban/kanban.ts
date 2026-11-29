import type { InferResponseType } from 'hono/client';
import type { LocationQuery, LocationQueryRaw } from 'vue-router';
import type { ApiClient } from '../../api.js';
import {
  emptyFilters,
  filtersFromQuery,
  filtersToQuery,
  type BacklogFilters,
  type Status,
} from '../backlog/backlog.js';
import type { PillTone } from '../ui/AppPill.vue';

type ActiveSprintBody = InferResponseType<ApiClient['api']['sprints']['active']['$get'], 200>;

/** `GET /api/sprints/active`: the active sprint (null when none), its tasks and warnings. */
export type ActiveSprint = ActiveSprintBody;
/** A task of the active sprint: a backlog item plus whether it was planned. */
export type KanbanItem = ActiveSprintBody['tasks'][number];
/** Multiple open sprints, or milestones of the active sprint that disagree. */
export type SprintWarning = ActiveSprintBody['sprintWarnings'][number];

export type ColumnKey = 'todo' | 'in-progress' | 'done';

/** The three columns. Abandoned tasks are closed, so they go to Done with an Abandoned badge. */
export const COLUMNS: readonly { key: ColumnKey; title: string }[] = [
  { key: 'todo', title: 'To do' },
  { key: 'in-progress', title: 'In progress' },
  { key: 'done', title: 'Done' },
];

export function columnOf(status: Status): ColumnKey {
  return status === 'abandoned' ? 'done' : status;
}

/** The items of each column, in the order given (the backlog order). */
export function byColumn(items: readonly KanbanItem[]): Record<ColumnKey, KanbanItem[]> {
  const columns: Record<ColumnKey, KanbanItem[]> = { todo: [], 'in-progress': [], done: [] };
  for (const item of items) columns[columnOf(item.status)].push(item);
  return columns;
}

/** Every status, as the Kanban filters offer them. */
export const KANBAN_STATUSES: readonly { value: Status; label: string; tone: PillTone }[] = [
  { value: 'todo', label: 'To do', tone: 'neutral' },
  { value: 'in-progress', label: 'In progress', tone: 'accent' },
  { value: 'done', label: 'Done', tone: 'success' },
  { value: 'abandoned', label: 'Abandoned', tone: 'neutral' },
];

/** The filters the Kanban offers, the same as the backlog's: repository, type, assignee, status. */
export const KANBAN_FILTER_KEYS = ['repo', 'type', 'assignee', 'status'] as const;

/**
 * The Kanban filters of a URL query. Other backlog filters are dropped, and so are statuses
 * that are not task statuses.
 */
export function kanbanFiltersFromQuery(query: LocationQuery): BacklogFilters {
  // The backlog accepts only open statuses: read `status` apart.
  const { status, ...rest } = query;
  const read = filtersFromQuery(rest);
  const filters = emptyFilters();
  for (const key of KANBAN_FILTER_KEYS) if (key !== 'status') filters[key] = read[key];
  const statuses = (status === undefined ? [] : Array.isArray(status) ? status : [status]).filter(
    (value): value is Status => KANBAN_STATUSES.some((known) => known.value === value),
  );
  filters.status = [...new Set(statuses)];
  return filters;
}

/** The URL query of the Kanban filters, without the empty ones. */
export function kanbanFiltersToQuery(filters: BacklogFilters): LocationQueryRaw {
  const kept = emptyFilters();
  for (const key of KANBAN_FILTER_KEYS) (kept[key] as string[]) = [...filters[key]];
  return filtersToQuery(kept);
}
