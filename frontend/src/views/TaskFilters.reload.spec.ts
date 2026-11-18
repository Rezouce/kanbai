import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import type { Router } from 'vue-router'
import { ALPHA, BETA, installAccountBackend, type RecordedCall } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installKanbanBackend, kanbanItem } from '../testing/fakeKanbanBackend'
import {
  closedSprintDetail,
  closedSprintItem,
  closedSprintSummary,
  installClosedSprintBackend,
} from '../testing/fakeClosedSprintBackend'
import { installTaskFilterOptionsBackend } from '../testing/fakeTaskFilterOptionsBackend'
// Loads (and transforms) the whole SPA once, while the file is collected. Without it the first
// test paid for that cold load inside its 5 s timeout and failed under the load of the full suite.
// `open()` still imports `mountApp` dynamically, so a reload (`vi.resetModules()`) gets fresh modules.
import '../testing/mountApp'

/**
 * TASK 139 (decision to validate by the product): the filters of each view (backlog, Kanban,
 * closed sprints) survive a reload of the page, through `sessionStorage`, one state per view.
 *
 * A reload is simulated by unmounting the SPA, loading every module again (`vi.resetModules()`,
 * so the in-memory `sessionViewFilters` is gone) and mounting it again; `sessionStorage` is kept,
 * as a browser does for a reload in the same tab. `localStorage` is never used for the filters.
 *
 * Restoring the filters only reads: the first request of the view carries them, the rows are the
 * API answer in the API order, nothing is written and the real backlog order is untouched.
 */

const WEBSITE = { id: 31, name: 'Website' }
const KANBAI = { id: 30, name: 'Kanbai' }
const FEATURE = { id: 50, name: 'Feature' }
const BUG = { id: 51, name: 'Bug' }
const ALICE = { id: 7, name: 'Alice Martin', avatar: null }
const CAROL = { id: 8, name: 'Carol Durand', avatar: null }

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

function alphaBacklog() {
  return [
    backlogTask(103, ALPHA, { title: 'C top', backlogPosition: -5, project: KANBAI, type: FEATURE }),
    backlogTask(101, ALPHA, {
      title: 'A second',
      backlogPosition: 2,
      project: WEBSITE,
      type: BUG,
      assignees: [ALICE, CAROL],
      status: 'in_progress',
    }),
    backlogTask(104, ALPHA, { title: 'D third', backlogPosition: 4, project: WEBSITE, type: FEATURE, assignees: [CAROL] }),
    backlogTask(102, ALPHA, { title: 'B last', backlogPosition: 9, project: KANBAI, type: BUG, assignees: [ALICE] }),
  ]
}

function kanbanItems() {
  return [
    kanbanItem(10, { title: 'Specs', team: ALPHA, status: 'todo', backlogPosition: 2, project: KANBAI, type: FEATURE }),
    kanbanItem(11, { title: 'Login', team: ALPHA, status: 'in_progress', backlogPosition: 5, project: WEBSITE, type: BUG }),
    kanbanItem(12, { title: 'Release', team: ALPHA, status: 'done', backlogPosition: 1, project: KANBAI, type: BUG }),
  ]
}

function setup() {
  const account = installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  const backlog = installBacklogBackend({ teams: [ALPHA, BETA], backlogs: { [ALPHA.id]: alphaBacklog(), [BETA.id]: [] } })
  const kanban = installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: kanbanItems() } } })
  const closed = installClosedSprintBackend({
    lists: { [ALPHA.id]: [closedSprintSummary(21, { name: 'Sprint 21' })] },
    sprints: {
      21: closedSprintDetail(21, [
        closedSprintItem(5, { task: { title: 'Closed A', project: KANBAI } }),
        closedSprintItem(6, { task: { title: 'Closed B', project: WEBSITE } }),
      ]),
    },
  })
  installTaskFilterOptionsBackend({
    projects: [KANBAI, WEBSITE],
    types: [BUG, FEATURE],
    developers: [
      { id: ALICE.id, name: ALICE.name },
      { id: CAROL.id, name: CAROL.name },
    ],
  })
  return { account, backlog, kanban, closed }
}

const mounted: VueWrapper[] = []

beforeEach(() => {
  sessionStorage.clear()
  localStorage.clear()
})

afterEach(async () => {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.unstubAllGlobals()
  ;(await import('../api/taskFilters')).sessionViewFilters.clear()
  sessionStorage.clear()
  localStorage.clear()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

/** Opens the SPA at `path` with the modules currently loaded (first page load). */
async function open(path: string): Promise<{ wrapper: VueWrapper; router: Router }> {
  const { mountApp } = await import('../testing/mountApp')
  const app = await mountApp(path)
  mounted.push(app.wrapper)
  await settle()
  return app
}

/** Reloads the page at `path`: the SPA and its in-memory state are gone, sessionStorage is kept. */
async function reload(path: string): Promise<{ wrapper: VueWrapper; router: Router }> {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.resetModules()
  return open(path)
}

async function go(router: Router, path: string): Promise<void> {
  await router.push(path)
  await settle()
}

function bar(wrapper: VueWrapper, view: string) {
  return wrapper.get(`[data-testid="${view}"] [data-testid="task-filter-bar"]`) as DOMWrapper<Element>
}

async function toggle(wrapper: VueWrapper, view: string, testId: string): Promise<void> {
  await bar(wrapper, view).get(`[data-testid="${testId}"]`).trigger('click')
  await settle()
}

function checkedIds(wrapper: VueWrapper, view: string): string[] {
  return bar(wrapper, view)
    .findAll('input[type="checkbox"]')
    .filter((input) => (input.element as HTMLInputElement).checked)
    .map((input) => input.attributes('data-testid') as string)
    .sort()
}

function gets(calls: RecordedCall[], pathPattern: RegExp): RecordedCall[] {
  return calls.filter((c) => c.method === 'GET' && pathPattern.test(c.url.split('?')[0]))
}

function filterParams(call: RecordedCall | undefined): Record<string, string[]> {
  expect(call, 'a matching GET').toBeDefined()
  const query = new URL(call!.url, 'http://localhost').searchParams
  const result: Record<string, string[]> = {}
  for (const name of ['project', 'type', 'assignee', 'team', 'status']) {
    const values = query.getAll(name)
    if (values.length > 0) result[name] = values
  }
  return result
}

const BACKLOG_PATH = /^\/api\/teams\/\d+\/backlog$/
const KANBAN_PATH = /^\/api\/teams\/\d+\/kanban$/
const SPRINT_PATH = /^\/api\/sprints\/\d+$/

function backlogRowIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid="view-backlog"] [data-testid="backlog-task"]')
    .map((row) => Number(row.attributes('data-task-id')))
}

function kanbanCardIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid="view-kanban"] [data-testid="kanban-card"]')
    .map((card) => Number(card.attributes('data-task-id')))
}

function writes(...callLists: RecordedCall[][]): RecordedCall[] {
  return callLists.flat().filter((call) => call.method !== 'GET')
}

describe('TASK 139: the filters of a view survive a reload of the page', () => {
  it('restores the backlog filters after a reload, and the first request carries them', async () => {
    const { backlog } = setup()
    const first = await open('/backlog')
    await toggle(first.wrapper, 'view-backlog', 'task-filter-project-31')
    await toggle(first.wrapper, 'view-backlog', 'task-filter-assignee-8')
    const before = backlog.calls.length

    const { wrapper } = await reload('/backlog')

    expect(checkedIds(wrapper, 'view-backlog')).toEqual(['task-filter-assignee-8', 'task-filter-project-31'])
    const afterReload = gets(backlog.calls.slice(before), BACKLOG_PATH)
    expect(afterReload.length).toBeGreaterThan(0)
    expect(filterParams(afterReload[0])).toEqual({ project: ['31'], assignee: ['8'] })
    expect(backlogRowIds(wrapper)).toEqual([101, 104])
  })

  it('restores the Kanban filters after a reload', async () => {
    const { kanban } = setup()
    const first = await open('/kanban')
    await toggle(first.wrapper, 'view-kanban', 'task-filter-status-done')

    const { wrapper } = await reload('/kanban')

    expect(checkedIds(wrapper, 'view-kanban')).toEqual(['task-filter-status-done'])
    expect(filterParams(gets(kanban.calls, KANBAN_PATH).at(-1))).toEqual({ status: ['done'] })
    expect(kanbanCardIds(wrapper)).toEqual([12])
  })

  it('restores the closed sprints filters after a reload, for the sprint opened then', async () => {
    const { closed } = setup()
    const first = await open('/sprints/closed')
    await toggle(first.wrapper, 'view-closed-sprints', 'task-filter-type-51')

    const { wrapper } = await reload('/sprints/closed')
    expect(checkedIds(wrapper, 'view-closed-sprints')).toEqual(['task-filter-type-51'])
    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()

    expect(filterParams(gets(closed.calls, SPRINT_PATH).at(-1))).toEqual({ type: ['51'] })
  })

  it('keeps the views independent after a reload', async () => {
    const { backlog, kanban } = setup()
    const first = await open('/backlog')
    await toggle(first.wrapper, 'view-backlog', 'task-filter-project-31')
    await go(first.router, '/kanban')
    await toggle(first.wrapper, 'view-kanban', 'task-filter-status-done')

    const { wrapper, router } = await reload('/kanban')
    expect(checkedIds(wrapper, 'view-kanban')).toEqual(['task-filter-status-done'])
    expect(filterParams(gets(kanban.calls, KANBAN_PATH).at(-1))).toEqual({ status: ['done'] })

    await go(router, '/backlog')
    expect(checkedIds(wrapper, 'view-backlog')).toEqual(['task-filter-project-31'])
    expect(filterParams(gets(backlog.calls, BACKLOG_PATH).at(-1))).toEqual({ project: ['31'] })

    await go(router, '/sprints/closed')
    expect(checkedIds(wrapper, 'view-closed-sprints')).toEqual([])
  })

  it('keeps a filter reset after a reload: no filter comes back', async () => {
    const { backlog } = setup()
    const first = await open('/backlog')
    await toggle(first.wrapper, 'view-backlog', 'task-filter-type-50')
    await bar(first.wrapper, 'view-backlog').get('[data-testid="task-filter-reset"]').trigger('click')
    await settle()

    const { wrapper } = await reload('/backlog')

    expect(checkedIds(wrapper, 'view-backlog')).toEqual([])
    expect(filterParams(gets(backlog.calls, BACKLOG_PATH).at(-1))).toEqual({})
    expect(backlogRowIds(wrapper)).toEqual([103, 101, 104, 102])
  })

  it('restoring the filters never writes, never re-sorts and never changes the backlog data', async () => {
    const { account, backlog, kanban, closed } = setup()
    const positions = alphaBacklog().map((task) => [task.id, task.backlogPosition])
    const first = await open('/backlog')
    const initialOrder = backlogRowIds(first.wrapper)
    await toggle(first.wrapper, 'view-backlog', 'task-filter-project-30')

    const { wrapper } = await reload('/backlog')

    // Shown tasks stay in the backlog order (positions -5 then 9), never re-sorted.
    expect(backlogRowIds(wrapper)).toEqual([103, 102])
    await bar(wrapper, 'view-backlog').get('[data-testid="task-filter-reset"]').trigger('click')
    await settle()

    expect(backlogRowIds(wrapper)).toEqual(initialOrder)
    expect(writes(account.calls, backlog.calls, kanban.calls, closed.calls)).toEqual([])
    expect(backlog.backend.backlogs[ALPHA.id].map((task) => [task.id, task.backlogPosition])).toEqual(positions)
  })

  it('keeps the filters in sessionStorage only, never in localStorage', async () => {
    setup()
    const first = await open('/backlog')
    await toggle(first.wrapper, 'view-backlog', 'task-filter-project-31')
    await go(first.router, '/kanban')
    await toggle(first.wrapper, 'view-kanban', 'task-filter-status-todo')

    expect(sessionStorage.length).toBeGreaterThan(0)
    expect(localStorage.length).toBe(0)
  })

  it('without the session storage (new tab), a view starts with no filter', async () => {
    const { backlog } = setup()
    const first = await open('/backlog')
    await toggle(first.wrapper, 'view-backlog', 'task-filter-project-31')
    sessionStorage.clear()

    const { wrapper } = await reload('/backlog')

    expect(checkedIds(wrapper, 'view-backlog')).toEqual([])
    expect(filterParams(gets(backlog.calls, BACKLOG_PATH).at(-1))).toEqual({})
  })
})
