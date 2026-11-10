import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createViewFilterStore, emptyTaskFilters, type TaskFilters } from './taskFilters'

/**
 * TASK 139 (decision to validate by the product): the filters of a view are kept in memory for
 * the session of the SPA AND restored after a reload of the page through `sessionStorage`, one
 * state per view. `localStorage` is never used for this state.
 *
 * - `createViewFilterStore(storage?)` (src/api/taskFilters.ts): `storage` is an optional
 *   `Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> | null`. Without it the store lives in
 *   memory only (TASK 103 behaviour). With it, `set` also writes the state there and a new store
 *   built on the same storage (a reload) reads it back; `clear` also forgets it there.
 * - Every access to the storage is wrapped in try/catch: a storage that throws, or unreadable
 *   content, never breaks the store, which keeps working in memory.
 * - `sessionViewFilters` is built on `sessionStorage` (read lazily, inside the try/catch: a page
 *   where `sessionStorage` itself is unavailable still loads and filters in memory).
 * - Restoring a state is read-only: it never changes the filters given to `set`.
 */

type FilterStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>

/** A sessionStorage-like Map, kept across "reloads" (new stores built on it). */
function memoryStorage(): FilterStorage & { entries: Map<string, string> } {
  const entries = new Map<string, string>()
  return {
    entries,
    getItem: (key) => entries.get(key) ?? null,
    setItem: (key, value) => {
      entries.set(key, String(value))
    },
    removeItem: (key) => {
      entries.delete(key)
    },
  }
}

function throwingStorage(): FilterStorage {
  const fail = () => {
    throw new DOMException('The quota has been exceeded.', 'QuotaExceededError')
  }
  return { getItem: fail, setItem: fail, removeItem: fail }
}

async function reloadedSessionViewFilters() {
  vi.resetModules()
  return (await import('./taskFilters')).sessionViewFilters
}

beforeEach(() => {
  sessionStorage.clear()
  localStorage.clear()
})

afterEach(async () => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  ;(await import('./taskFilters')).sessionViewFilters.clear()
  sessionStorage.clear()
  localStorage.clear()
})

describe('createViewFilterStore with a storage (TASK 139)', () => {
  it('restores the filters of a view in a new store built on the same storage (a reload)', () => {
    const storage = memoryStorage()
    createViewFilterStore(storage).set('backlog', { ...emptyTaskFilters(), projectIds: [31], statuses: ['todo'] })

    const reloaded = createViewFilterStore(storage)

    expect(reloaded.get('backlog')).toEqual({ ...emptyTaskFilters(), projectIds: [31], statuses: ['todo'] })
  })

  it('keeps the values in the order selected after a reload', () => {
    const storage = memoryStorage()
    createViewFilterStore(storage).set('kanban', { ...emptyTaskFilters(), assigneeIds: [8, 7, 9] })

    expect(createViewFilterStore(storage).get('kanban').assigneeIds).toEqual([8, 7, 9])
  })

  it('keeps the views independent after a reload', () => {
    const storage = memoryStorage()
    const before = createViewFilterStore(storage)
    before.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })
    before.set('kanban', { ...emptyTaskFilters(), statuses: ['done'] })

    const reloaded = createViewFilterStore(storage)

    expect(reloaded.get('backlog')).toEqual({ ...emptyTaskFilters(), projectIds: [1] })
    expect(reloaded.get('kanban')).toEqual({ ...emptyTaskFilters(), statuses: ['done'] })
    expect(reloaded.get('closed-sprints')).toEqual(emptyTaskFilters())
  })

  it('changing one view after a reload leaves the other views as they were', () => {
    const storage = memoryStorage()
    const before = createViewFilterStore(storage)
    before.set('backlog', { ...emptyTaskFilters(), typeIds: [50] })
    before.set('kanban', { ...emptyTaskFilters(), teamIds: [2] })

    createViewFilterStore(storage).set('kanban', emptyTaskFilters())
    const again = createViewFilterStore(storage)

    expect(again.get('backlog')).toEqual({ ...emptyTaskFilters(), typeIds: [50] })
    expect(again.get('kanban')).toEqual(emptyTaskFilters())
  })

  it('restores the last state written for a view', () => {
    const storage = memoryStorage()
    const before = createViewFilterStore(storage)
    before.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })
    before.set('backlog', { ...emptyTaskFilters(), projectIds: [2] })

    expect(createViewFilterStore(storage).get('backlog').projectIds).toEqual([2])
  })

  it('clear also forgets the stored state: a reload then finds no filter', () => {
    const storage = memoryStorage()
    const before = createViewFilterStore(storage)
    before.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })
    before.set('kanban', { ...emptyTaskFilters(), statuses: ['done'] })

    before.clear()
    const reloaded = createViewFilterStore(storage)

    expect(reloaded.get('backlog')).toEqual(emptyTaskFilters())
    expect(reloaded.get('kanban')).toEqual(emptyTaskFilters())
  })

  it('never changes the filters it is given, nor returns an object shared with the storage', () => {
    const storage = memoryStorage()
    const store = createViewFilterStore(storage)
    const filters: TaskFilters = { ...emptyTaskFilters(), projectIds: [30, 31], typeIds: [51] }
    const snapshot = JSON.parse(JSON.stringify(filters))

    store.set('backlog', filters)
    const read = store.get('backlog')
    read.projectIds.push(99)

    expect(filters).toEqual(snapshot)
    expect(store.get('backlog').projectIds).toEqual([30, 31])
    expect(createViewFilterStore(storage).get('backlog').projectIds).toEqual([30, 31])
  })

  it('still works in memory when every access to the storage throws', () => {
    const store = createViewFilterStore(throwingStorage())

    expect(store.get('backlog')).toEqual(emptyTaskFilters())
    expect(() => store.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })).not.toThrow()
    expect(store.get('backlog')).toEqual({ ...emptyTaskFilters(), projectIds: [1] })
    expect(() => store.clear()).not.toThrow()
    expect(store.get('backlog')).toEqual(emptyTaskFilters())
  })

  it('gives empty filters when the stored content cannot be read', () => {
    const storage: FilterStorage = {
      getItem: () => '{not json',
      setItem: () => undefined,
      removeItem: () => undefined,
    }

    const store = createViewFilterStore(storage)

    expect(store.get('backlog')).toEqual(emptyTaskFilters())
    expect(store.get('kanban')).toEqual(emptyTaskFilters())
  })

  it('without a storage, stays in memory only (TASK 103 behaviour)', () => {
    const storage = memoryStorage()
    createViewFilterStore().set('backlog', { ...emptyTaskFilters(), projectIds: [1] })

    expect(createViewFilterStore().get('backlog')).toEqual(emptyTaskFilters())
    expect(storage.entries.size).toBe(0)
    expect(sessionStorage.length).toBe(0)
    expect(localStorage.length).toBe(0)
  })
})

describe('sessionViewFilters across a reload of the page (TASK 139)', () => {
  it('restores the filters of a view after a reload (modules loaded again)', async () => {
    const first = (await import('./taskFilters')).sessionViewFilters
    first.set('backlog', { ...emptyTaskFilters(), projectIds: [31], typeIds: [51] })

    const reloaded = await reloadedSessionViewFilters()

    expect(reloaded).not.toBe(first)
    expect(reloaded.get('backlog')).toEqual({ ...emptyTaskFilters(), projectIds: [31], typeIds: [51] })
  })

  it('keeps the three views independent after a reload', async () => {
    const first = (await import('./taskFilters')).sessionViewFilters
    first.set('backlog', { ...emptyTaskFilters(), assigneeIds: [7] })
    first.set('kanban', { ...emptyTaskFilters(), statuses: ['in_progress'] })

    const reloaded = await reloadedSessionViewFilters()

    expect(reloaded.get('backlog')).toEqual({ ...emptyTaskFilters(), assigneeIds: [7] })
    expect(reloaded.get('kanban')).toEqual({ ...emptyTaskFilters(), statuses: ['in_progress'] })
    expect(reloaded.get('closed-sprints')).toEqual(emptyTaskFilters())
  })

  it('writes the state in sessionStorage, never in localStorage', async () => {
    const setItem = vi.spyOn(Storage.prototype, 'setItem')
    const getItem = vi.spyOn(Storage.prototype, 'getItem')
    const first = (await import('./taskFilters')).sessionViewFilters

    first.set('backlog', { ...emptyTaskFilters(), projectIds: [31] })
    ;(await reloadedSessionViewFilters()).get('backlog')

    expect(sessionStorage.length).toBeGreaterThan(0)
    expect(localStorage.length).toBe(0)
    expect(setItem.mock.contexts.length).toBeGreaterThan(0)
    for (const context of [...setItem.mock.contexts, ...getItem.mock.contexts]) {
      expect(context).not.toBe(localStorage)
    }
  })

  it('does not restore anything from localStorage', async () => {
    const first = (await import('./taskFilters')).sessionViewFilters
    first.set('backlog', { ...emptyTaskFilters(), projectIds: [31] })
    // Whatever the key, copy the session state into localStorage, then lose the session.
    for (let index = 0; index < sessionStorage.length; index++) {
      const key = sessionStorage.key(index)!
      localStorage.setItem(key, sessionStorage.getItem(key)!)
    }
    sessionStorage.clear()

    const reloaded = await reloadedSessionViewFilters()

    expect(reloaded.get('backlog')).toEqual(emptyTaskFilters())
  })

  it('clear forgets the filters in sessionStorage too', async () => {
    const first = (await import('./taskFilters')).sessionViewFilters
    first.set('backlog', { ...emptyTaskFilters(), projectIds: [31] })

    first.clear()
    const reloaded = await reloadedSessionViewFilters()

    expect(reloaded.get('backlog')).toEqual(emptyTaskFilters())
  })

  it('keeps working in memory when sessionStorage throws on every call', async () => {
    vi.stubGlobal('sessionStorage', throwingStorage())

    const store = await reloadedSessionViewFilters()

    expect(store.get('backlog')).toEqual(emptyTaskFilters())
    expect(() => store.set('backlog', { ...emptyTaskFilters(), teamIds: [2] })).not.toThrow()
    expect(store.get('backlog')).toEqual({ ...emptyTaskFilters(), teamIds: [2] })
    expect(store.get('kanban')).toEqual(emptyTaskFilters())
  })

  it('loads and works in memory when sessionStorage itself cannot be reached', async () => {
    const restore = makeSessionStorageUnreachable()
    try {
      const store = await reloadedSessionViewFilters()

      expect(store.get('backlog')).toEqual(emptyTaskFilters())
      expect(() => store.set('backlog', { ...emptyTaskFilters(), projectIds: [1] })).not.toThrow()
      expect(store.get('backlog')).toEqual({ ...emptyTaskFilters(), projectIds: [1] })
      expect(() => store.clear()).not.toThrow()
      expect(localStorage.length).toBe(0)
    } finally {
      restore()
    }
  })
})

/** Makes reading `sessionStorage` throw (e.g. storage disabled by the browser), on window and globalThis. */
function makeSessionStorageUnreachable(): () => void {
  const targets: object[] = [globalThis]
  if (typeof window !== 'undefined' && (window as object) !== globalThis) targets.push(window)
  const saved = targets.map((target) => [target, Object.getOwnPropertyDescriptor(target, 'sessionStorage')] as const)

  for (const target of targets) {
    Object.defineProperty(target, 'sessionStorage', {
      configurable: true,
      get() {
        throw new DOMException('Access is denied for this document.', 'SecurityError')
      },
    })
  }

  return () => {
    for (const [target, descriptor] of saved) {
      if (descriptor) Object.defineProperty(target, 'sessionStorage', descriptor)
      else delete (target as Record<string, unknown>).sessionStorage
    }
  }
}
