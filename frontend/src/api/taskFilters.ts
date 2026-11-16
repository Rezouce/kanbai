/** Task status as the filters name it (App\Domain\Task\TaskStatus values). */
export type TaskStatusFilter = 'todo' | 'in_progress' | 'done'

/**
 * Combinable filters shared by the backlog, the Kanban and the closed sprints. Values of one
 * filter are ORed, the filters are ANDed; an empty list adds nothing.
 */
export interface TaskFilters {
  projectIds: number[]
  typeIds: number[]
  assigneeIds: number[]
  teamIds: number[]
  statuses: TaskStatusFilter[]
}

/** Maps each filter key to the type of its values. */
type FilterValue<K extends keyof TaskFilters> = TaskFilters[K][number]

/** Filters with every list empty (no filter). */
export function emptyTaskFilters(): TaskFilters {
  return { projectIds: [], typeIds: [], assigneeIds: [], teamIds: [], statuses: [] }
}

/**
 * Adds the value to the list of the key when absent, removes it when present. Returns a new
 * object; the order of selection is kept and a list never holds duplicates.
 */
export function toggleFilterValue<K extends keyof TaskFilters>(
  filters: TaskFilters,
  key: K,
  value: FilterValue<K>,
): TaskFilters {
  const current = filters[key] as FilterValue<K>[]
  const next = current.includes(value) ? current.filter((item) => item !== value) : [...current, value]

  return { ...copyFilters(filters), [key]: next }
}

/** Whether at least one filter has a value. */
export function hasActiveFilters(filters: TaskFilters): boolean {
  return (
    filters.projectIds.length > 0 ||
    filters.typeIds.length > 0 ||
    filters.assigneeIds.length > 0 ||
    filters.teamIds.length > 0 ||
    filters.statuses.length > 0
  )
}

/**
 * The filters as repeated query parameters (project, type, assignee, team, status), values in the
 * order selected; empty lists add nothing. Absent lists are treated as empty.
 */
export function filtersToQuery(filters: Partial<TaskFilters>): URLSearchParams {
  const params = new URLSearchParams()
  for (const value of filters.projectIds ?? []) params.append('project', String(value))
  for (const value of filters.typeIds ?? []) params.append('type', String(value))
  for (const value of filters.assigneeIds ?? []) params.append('assignee', String(value))
  for (const value of filters.teamIds ?? []) params.append('team', String(value))
  for (const value of filters.statuses ?? []) params.append('status', value)

  return params
}

/**
 * The filters as a vue-router query object (same names as filtersToQuery, repeated parameters as
 * arrays), e.g. to link to the meeting view with the filters of the current view.
 */
export function filtersToRouteQuery(filters: Partial<TaskFilters>): Record<string, string[]> {
  const query: Record<string, string[]> = {}
  for (const [key, value] of filtersToQuery(filters)) {
    ;(query[key] ??= []).push(value)
  }

  return query
}

/** Per-view filter state: each view key keeps its own filters. */
export interface ViewFilterStore {
  /** The filters of the view (a copy), empty when the view was never written. */
  get(viewKey: string): TaskFilters
  /** Replaces the filters of the view (a copy is stored). */
  set(viewKey: string, filters: TaskFilters): void
  /** Forgets the filters of every view. */
  clear(): void
}

/** The part of Storage the filter store needs. */
type FilterStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>

/** Storage key holding the filters of every view (one JSON entry, one sub-state per view). */
const STORAGE_KEY = 'kanbai.taskFilters'

/**
 * An independent filter state per view (backlog, Kanban, closed sprints...). Without storage the
 * state lives in memory only; with one it is also written at each change and read back by a new
 * store (a reload). Every access to the storage is guarded: a failing storage never breaks the store.
 */
export function createViewFilterStore(storage?: FilterStorage | null): ViewFilterStore {
  return buildViewFilterStore(() => storage ?? null)
}

function buildViewFilterStore(resolveStorage: () => FilterStorage | null): ViewFilterStore {
  const states = new Map<string, TaskFilters>()
  let loaded = false

  const storageOrNull = (): FilterStorage | null => {
    try {
      return resolveStorage()
    } catch {
      return null
    }
  }

  const load = (): void => {
    if (loaded) return
    loaded = true
    try {
      const raw = storageOrNull()?.getItem(STORAGE_KEY)
      if (!raw) return
      const parsed: unknown = JSON.parse(raw)
      if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) return
      for (const [viewKey, value] of Object.entries(parsed)) {
        states.set(viewKey, sanitizeFilters(value))
      }
    } catch {
      // Unreadable or unreachable storage: start without filters.
    }
  }

  const save = (): void => {
    try {
      storageOrNull()?.setItem(STORAGE_KEY, JSON.stringify(Object.fromEntries(states)))
    } catch {
      // Quota or blocked storage: the state stays in memory.
    }
  }

  return {
    get: (viewKey) => {
      load()
      return copyFilters(states.get(viewKey) ?? emptyTaskFilters())
    },
    set: (viewKey, filters) => {
      load()
      states.set(viewKey, copyFilters(filters))
      save()
    },
    clear: () => {
      loaded = true
      states.clear()
      try {
        storageOrNull()?.removeItem(STORAGE_KEY)
      } catch {
        // Ignored: the memory state is already empty.
      }
    },
  }
}

/** The filter state of the views: in memory for the SPA session, restored after a reload via sessionStorage. */
export const sessionViewFilters: ViewFilterStore = buildViewFilterStore(() => sessionStorage)

/** A stored value as valid filters: unknown shapes and values of the wrong type are dropped. */
function sanitizeFilters(value: unknown): TaskFilters {
  const source = typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : {}
  const numbers = (list: unknown): number[] =>
    Array.isArray(list) ? Array.from(new Set(list.filter((item): item is number => Number.isInteger(item)))) : []
  const statuses = Array.isArray(source.statuses)
    ? source.statuses.filter((item): item is TaskStatusFilter => item === 'todo' || item === 'in_progress' || item === 'done')
    : []

  return {
    projectIds: numbers(source.projectIds),
    typeIds: numbers(source.typeIds),
    assigneeIds: numbers(source.assigneeIds),
    teamIds: numbers(source.teamIds),
    statuses,
  }
}

function copyFilters(filters: TaskFilters): TaskFilters {
  return {
    projectIds: [...filters.projectIds],
    typeIds: [...filters.typeIds],
    assigneeIds: [...filters.assigneeIds],
    teamIds: [...filters.teamIds],
    statuses: [...filters.statuses],
  }
}
