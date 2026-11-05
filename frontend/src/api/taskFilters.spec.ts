import { describe, expect, it } from 'vitest'
import {
  createViewFilterStore,
  emptyTaskFilters,
  filtersToQuery,
  hasActiveFilters,
  toggleFilterValue,
  type TaskFilters,
} from './taskFilters'

/**
 * TASK 057: client-side model of the combinable task filters (project, type, assignee, team,
 * status), shared by the backlog, the Kanban and the closed sprints.
 *
 * - emptyTaskFilters(): every list empty.
 * - toggleFilterValue(filters, key, value): returns a NEW object; adds the value to the list of
 *   the key when absent, removes it when present. Lists never hold duplicates.
 * - hasActiveFilters(filters): true when at least one list is not empty.
 * - filtersToQuery(filters): URLSearchParams with the repeated parameters project, type, assignee,
 *   team, status, values in the order selected; empty lists add nothing.
 * - createViewFilterStore(): one independent filter state per view key; a view that was never
 *   written starts empty; writing one view never changes another.
 */

describe('emptyTaskFilters', () => {
  it('has every list empty', () => {
    expect(emptyTaskFilters()).toEqual({
      projectIds: [],
      typeIds: [],
      assigneeIds: [],
      teamIds: [],
      statuses: [],
    })
  })

  it('returns a new object each time', () => {
    expect(emptyTaskFilters()).not.toBe(emptyTaskFilters())
  })
})

describe('toggleFilterValue', () => {
  it('adds a value that is absent', () => {
    const next = toggleFilterValue(emptyTaskFilters(), 'typeIds', 4)

    expect(next.typeIds).toEqual([4])
  })

  it('keeps several values of one filter in the order selected', () => {
    let filters = toggleFilterValue(emptyTaskFilters(), 'typeIds', 4)
    filters = toggleFilterValue(filters, 'typeIds', 2)

    expect(filters.typeIds).toEqual([4, 2])
  })

  it('removes a value that is present', () => {
    let filters = toggleFilterValue(emptyTaskFilters(), 'typeIds', 4)
    filters = toggleFilterValue(filters, 'typeIds', 2)
    filters = toggleFilterValue(filters, 'typeIds', 4)

    expect(filters.typeIds).toEqual([2])
  })

  it('works on statuses', () => {
    const filters = toggleFilterValue(emptyTaskFilters(), 'statuses', 'in_progress')

    expect(filters.statuses).toEqual(['in_progress'])
  })

  it('does not mutate the filters it receives', () => {
    const before = emptyTaskFilters()
    toggleFilterValue(before, 'projectIds', 1)

    expect(before.projectIds).toEqual([])
  })

  it('does not touch the other filters', () => {
    const start: TaskFilters = { ...emptyTaskFilters(), teamIds: [7] }
    const next = toggleFilterValue(start, 'assigneeIds', 3)

    expect(next.teamIds).toEqual([7])
    expect(next.assigneeIds).toEqual([3])
  })
})

describe('hasActiveFilters', () => {
  it('is false when every list is empty', () => {
    expect(hasActiveFilters(emptyTaskFilters())).toBe(false)
  })

  it('is true as soon as one list is not empty', () => {
    expect(hasActiveFilters({ ...emptyTaskFilters(), statuses: ['done'] })).toBe(true)
  })
})

describe('filtersToQuery', () => {
  it('adds nothing for empty filters', () => {
    expect(filtersToQuery(emptyTaskFilters()).toString()).toBe('')
  })

  it('repeats each parameter once per value, in the order selected', () => {
    const query = filtersToQuery({
      projectIds: [3],
      typeIds: [2, 9],
      assigneeIds: [],
      teamIds: [1],
      statuses: ['todo', 'done'],
    })

    expect(query.getAll('project')).toEqual(['3'])
    expect(query.getAll('type')).toEqual(['2', '9'])
    expect(query.getAll('team')).toEqual(['1'])
    expect(query.getAll('status')).toEqual(['todo', 'done'])
    expect(query.has('assignee')).toBe(false)
  })

  it('maps assigneeIds to the assignee parameter', () => {
    const query = filtersToQuery({ ...emptyTaskFilters(), assigneeIds: [5, 6] })

    expect(query.getAll('assignee')).toEqual(['5', '6'])
  })
})

describe('createViewFilterStore', () => {
  it('gives an empty filter state to a view that was never written', () => {
    const store = createViewFilterStore()

    expect(store.get('backlog')).toEqual(emptyTaskFilters())
  })

  it('keeps the state of each view separate', () => {
    const store = createViewFilterStore()
    store.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })
    store.set('kanban', { ...emptyTaskFilters(), statuses: ['in_progress'] })

    expect(store.get('backlog').projectIds).toEqual([1])
    expect(store.get('backlog').statuses).toEqual([])
    expect(store.get('kanban').statuses).toEqual(['in_progress'])
    expect(store.get('kanban').projectIds).toEqual([])
    expect(store.get('closed-sprints')).toEqual(emptyTaskFilters())
  })

  it('keeps the state of a view until it is changed again', () => {
    const store = createViewFilterStore()
    store.set('backlog', { ...emptyTaskFilters(), teamIds: [2] })

    expect(store.get('backlog').teamIds).toEqual([2])
  })

  it('does not share the object it stores with its callers', () => {
    const store = createViewFilterStore()
    const filters = { ...emptyTaskFilters(), typeIds: [1] }
    store.set('backlog', filters)
    filters.typeIds.push(2)

    expect(store.get('backlog').typeIds).toEqual([1])
  })
})
