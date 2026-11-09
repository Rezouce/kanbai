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

/** Per-view filter state: each view key keeps its own filters. */
export interface ViewFilterStore {
  /** The filters of the view (a copy), empty when the view was never written. */
  get(viewKey: string): TaskFilters
  /** Replaces the filters of the view (a copy is stored). */
  set(viewKey: string, filters: TaskFilters): void
  /** Forgets the filters of every view. */
  clear(): void
}

/** An independent filter state per view (backlog, Kanban, closed sprints...). */
export function createViewFilterStore(): ViewFilterStore {
  const states = new Map<string, TaskFilters>()

  return {
    get: (viewKey) => copyFilters(states.get(viewKey) ?? emptyTaskFilters()),
    set: (viewKey, filters) => {
      states.set(viewKey, copyFilters(filters))
    },
    clear: () => states.clear(),
  }
}

/** The filter state of the views, kept in memory for the whole session of the SPA. */
export const sessionViewFilters: ViewFilterStore = createViewFilterStore()

function copyFilters(filters: TaskFilters): TaskFilters {
  return {
    projectIds: [...filters.projectIds],
    typeIds: [...filters.typeIds],
    assigneeIds: [...filters.assigneeIds],
    teamIds: [...filters.teamIds],
    statuses: [...filters.statuses],
  }
}
