import type { InferResponseType } from 'hono/client';
import type { LocationQuery, LocationQueryRaw } from 'vue-router';
import type { ApiClient } from '../../api.js';
import type { PillTone } from '../ui/AppPill.vue';

type BacklogBody = InferResponseType<ApiClient['api']['backlog']['$get'], 200>;

/** A task of `GET /api/backlog`. */
export type BacklogItem = BacklogBody['items'][number];
/** A repository the backlog could not read, or read with a problem. */
export type BacklogWarning = BacklogBody['warnings'][number];
export type Priority = BacklogItem['priority'];
export type Status = BacklogItem['status'];

export const PRIORITIES: readonly { value: Priority; label: string; tone: PillTone }[] = [
  { value: 'critical', label: 'Critical', tone: 'danger' },
  { value: 'high', label: 'High', tone: 'orange' },
  { value: 'normal', label: 'Normal', tone: 'yellow' },
  { value: 'low', label: 'Low', tone: 'aqua' },
];

/** Statuses of the backlog. Done and abandoned tasks are closed, so never in it. */
export const BACKLOG_STATUSES: readonly { value: Status; label: string; tone: PillTone }[] = [
  { value: 'todo', label: 'To do', tone: 'neutral' },
  { value: 'in-progress', label: 'In progress', tone: 'accent' },
];

export function priorityOf(priority: Priority): { label: string; tone: PillTone } {
  return PRIORITIES.find((item) => item.value === priority) ?? { label: priority, tone: 'neutral' };
}

export function statusOf(status: Status): { label: string; tone: PillTone } {
  const known = BACKLOG_STATUSES.find((item) => item.value === status);
  if (known !== undefined) return known;
  return { label: status === 'done' ? 'Done' : 'Abandoned', tone: 'neutral' };
}

/** `host/path`, the way the backlog names and filters a repository. */
export function repoKey(repo: { readonly host: string; readonly path: string }): string {
  return `${repo.host}/${repo.path}`;
}

/** Route of the task detail screen: the `#` of the reference percent-encoded. */
export function taskRoute(ref: string): string {
  return `/tasks/${ref.replace('#', '%23')}`;
}

/** The URL `param` of the task routes. */
export function taskParam(item: Pick<BacklogItem, 'repo' | 'number'>) {
  return { host: item.repo.host, path: item.repo.path, number: String(item.number) };
}

/**
 * Story points typed by the user: `undefined` when left empty, `null` when not a number ≥ 0
 * (the server checks the canonical format).
 */
export function parseStoryPoints(text: string): number | null | undefined {
  const trimmed = text.trim();
  if (trimmed === '') return undefined;
  const value = Number(trimmed.replace(',', '.'));
  return Number.isFinite(value) && value >= 0 ? value : null;
}

/**
 * Backlog filters, as kept in the URL query and sent to `GET /api/backlog`, with the same names
 * and values. An empty value of `type` and `assignee` stands for "no type" and "unassigned".
 */
export interface BacklogFilters {
  repo: string[];
  type: string[];
  priority: Priority[];
  status: Status[];
  assignee: string[];
  ready: ('true' | 'false')[];
  blocked: ('true' | 'false')[];
  anomalies: 'true'[];
}

export type FilterKey = keyof BacklogFilters;

export const FILTER_KEYS: readonly FilterKey[] = [
  'repo',
  'type',
  'priority',
  'status',
  'assignee',
  'ready',
  'blocked',
  'anomalies',
];

/** Values a filter accepts, when it is a closed list; free text otherwise. */
const ALLOWED: Partial<Record<FilterKey, readonly string[]>> = {
  priority: PRIORITIES.map((item) => item.value),
  status: BACKLOG_STATUSES.map((item) => item.value),
  ready: ['true', 'false'],
  blocked: ['true', 'false'],
  anomalies: ['true'],
};

/** Filters where an empty value has a meaning ("no type", "unassigned"). */
const EMPTY_MEANS_NONE: readonly FilterKey[] = ['type', 'assignee'];

export function emptyFilters(): BacklogFilters {
  return {
    repo: [],
    type: [],
    priority: [],
    status: [],
    assignee: [],
    ready: [],
    blocked: [],
    anomalies: [],
  };
}

/**
 * The filters of a URL query. A value a closed filter does not know, and an empty repository, are
 * dropped, so a hand-edited URL never makes the API refuse the whole request. `?assignee` (no
 * `=`) reads as `assignee=`.
 */
export function filtersFromQuery(query: LocationQuery): BacklogFilters {
  const filters = emptyFilters();
  for (const key of FILTER_KEYS) {
    const raw = query[key];
    const values = (raw === undefined ? [] : Array.isArray(raw) ? raw : [raw]).map(
      (value) => value ?? '',
    );
    const allowed = ALLOWED[key];
    const kept =
      allowed !== undefined
        ? values.filter((value) => allowed.includes(value))
        : EMPTY_MEANS_NONE.includes(key)
          ? values
          : values.filter((value) => value !== '');
    (filters[key] as string[]) = [...new Set(kept)];
  }
  return filters;
}

/** The URL query of the filters, without the empty ones. */
export function filtersToQuery(filters: BacklogFilters): LocationQueryRaw {
  const query: LocationQueryRaw = {};
  for (const key of FILTER_KEYS) {
    if (filters[key].length > 0) query[key] = [...filters[key]];
  }
  return query;
}

export function hasFilters(filters: BacklogFilters): boolean {
  return FILTER_KEYS.some((key) => filters[key].length > 0);
}
