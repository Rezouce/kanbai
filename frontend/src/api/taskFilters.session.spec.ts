import { afterEach, describe, expect, it } from 'vitest'
import { createViewFilterStore, emptyTaskFilters, sessionViewFilters } from './taskFilters'

/**
 * TASK 103: the filter state of the views lives for the whole session of the SPA.
 * TASK 139: it is also kept in sessionStorage, so it survives a reload of the page (see
 * taskFilters.persistence.spec.ts); `clear()` forgets it there too.
 *
 * - `sessionViewFilters` (src/api/taskFilters.ts): the single ViewFilterStore shared by the views
 *   (keys 'backlog', 'kanban', 'closed-sprints'); leaving a view and coming back finds its filters
 *   again, and one view never sees the filters of another;
 * - `ViewFilterStore.clear()`: forgets the filters of every view (used by the tests between runs).
 */

describe('sessionViewFilters (TASK 103)', () => {
  afterEach(() => {
    sessionViewFilters.clear()
    sessionStorage.clear()
  })

  it('is one shared store: what a view writes is read back later', async () => {
    sessionViewFilters.set('backlog', { ...emptyTaskFilters(), typeIds: [4] })

    const again = (await import('./taskFilters')).sessionViewFilters

    expect(again).toBe(sessionViewFilters)
    expect(again.get('backlog').typeIds).toEqual([4])
  })

  it('keeps the views separate', () => {
    sessionViewFilters.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })
    sessionViewFilters.set('kanban', { ...emptyTaskFilters(), statuses: ['done'] })

    expect(sessionViewFilters.get('backlog')).toEqual({ ...emptyTaskFilters(), projectIds: [1] })
    expect(sessionViewFilters.get('kanban')).toEqual({ ...emptyTaskFilters(), statuses: ['done'] })
    expect(sessionViewFilters.get('closed-sprints')).toEqual(emptyTaskFilters())
  })
})

describe('ViewFilterStore.clear (TASK 103)', () => {
  it('forgets the filters of every view', () => {
    const store = createViewFilterStore()
    store.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })
    store.set('kanban', { ...emptyTaskFilters(), teamIds: [2] })

    store.clear()

    expect(store.get('backlog')).toEqual(emptyTaskFilters())
    expect(store.get('kanban')).toEqual(emptyTaskFilters())
  })
})
