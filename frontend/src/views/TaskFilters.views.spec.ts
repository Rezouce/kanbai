import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import type { Router } from 'vue-router'
import { mountApp } from '../testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from '../testing/fakeAccountBackend'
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
import { sessionViewFilters } from '../api/taskFilters'
import type { RecordedCall } from '../testing/fakeAccountBackend'

/**
 * TASK 103: combinable filters on the backlog (/backlog), the Kanban (/kanban) and the closed
 * sprints (/sprints/closed).
 *
 * - Each of the three views shows the reusable TaskFilterBar (components/task/TaskFilterBar.vue,
 *   see its spec: `task-filter-bar`, `task-filter-<filter>-<value>` checkboxes, `task-filter-reset`)
 *   inside its root (`view-backlog`, `view-kanban`, `view-closed-sprints`).
 * - The choices come from the API: projects GET /api/projects, types GET /api/task-types,
 *   assignees GET /api/developers, teams GET /api/teams?includeArchived=true (closed sprints
 *   only, TASK 157); the statuses are fixed. A failed
 *   listing leaves its group empty and never breaks the view.
 * - Changing the filters reloads the view with the filters as repeated query parameters
 *   (project, type, assignee, team, status): fetchBacklog (flags includeDone and
 *   includeInActiveSprint kept), fetchKanban, fetchClosedSprint (for the opened sprint, and for
 *   any sprint opened afterwards). The rows shown are the API answer, in the API order.
 * - One filter state per view, kept for the session in `sessionViewFilters` (keys 'backlog',
 *   'kanban', 'closed-sprints'): leaving a view and coming back restores its filters; the filters
 *   of a view never reach another view. TASK 139: that state also survives a reload of the page
 *   through sessionStorage (see TaskFilters.reload.spec.ts), so it is emptied between tests.
 * - Filtering only reads: no PUT/POST/PATCH/DELETE, and the real backlog order is untouched.
 */

const WEBSITE = { id: 31, name: 'Website' }
const KANBAI = { id: 30, name: 'Kanbai' }
const FEATURE = { id: 50, name: 'Feature' }
const BUG = { id: 51, name: 'Bug' }
const ALICE = { id: 7, name: 'Alice Martin', avatar: null }
const CAROL = { id: 8, name: 'Carol Durand', avatar: null }

// TASK 157: an archived team, offered only by the team filter of the closed sprints.
const GAMMA = { id: 3, name: 'Équipe Gamma', archived: true }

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
    backlogTask(110, ALPHA, { title: 'Done task', backlogPosition: 6, project: WEBSITE, type: BUG, status: 'done' }),
    backlogTask(102, ALPHA, { title: 'B last', backlogPosition: 9, project: KANBAI, type: BUG, assignees: [ALICE] }),
  ]
}

function kanbanItems() {
  return [
    kanbanItem(10, { title: 'Specs', team: ALPHA, status: 'todo', backlogPosition: 2, project: KANBAI, type: FEATURE }),
    kanbanItem(11, {
      title: 'Login',
      team: ALPHA,
      status: 'in_progress',
      backlogPosition: 5,
      project: WEBSITE,
      type: BUG,
      assignees: [ALICE],
    }),
    kanbanItem(12, { title: 'Release', team: ALPHA, status: 'done', backlogPosition: 1, project: KANBAI, type: BUG }),
    kanbanItem(13, { title: 'Docs', team: ALPHA, status: 'todo', backlogPosition: 3, project: WEBSITE, type: FEATURE }),
  ]
}

function setup() {
  const account = installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA, GAMMA] })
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
  const options = installTaskFilterOptionsBackend({
    projects: [KANBAI, WEBSITE],
    types: [BUG, FEATURE],
    developers: [
      { id: ALICE.id, name: ALICE.name },
      { id: CAROL.id, name: CAROL.name },
    ],
  })
  return { account, backlog, kanban, closed, options }
}

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.unstubAllGlobals()
  sessionViewFilters.clear()
  sessionStorage.clear()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

async function open(path: string): Promise<{ wrapper: VueWrapper; router: Router }> {
  const app = await mountApp(path)
  mounted.push(app.wrapper)
  await settle()
  return app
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

function isChecked(wrapper: VueWrapper, view: string, testId: string): boolean {
  return (bar(wrapper, view).get(`[data-testid="${testId}"]`).element as HTMLInputElement).checked
}

function checkedIds(wrapper: VueWrapper, view: string): string[] {
  return bar(wrapper, view)
    .findAll('input[type="checkbox"]')
    .filter((input) => (input.element as HTMLInputElement).checked)
    .map((input) => input.attributes('data-testid') as string)
}

function lastQuery(calls: RecordedCall[], pathPattern: RegExp): URLSearchParams {
  const call = [...calls].reverse().find((c) => c.method === 'GET' && pathPattern.test(c.url.split('?')[0]))
  expect(call, `a GET matching ${pathPattern}`).toBeDefined()
  return new URL(call!.url, 'http://localhost').searchParams
}

function filterParams(query: URLSearchParams): Record<string, string[]> {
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

describe('TASK 103: the filter bar is on the three views', () => {
  it.each([
    ['/backlog', 'view-backlog'],
    ['/kanban', 'view-kanban'],
    ['/sprints/closed', 'view-closed-sprints'],
  ])('shows the filter bar on %s with the choices of the API', async (path, view) => {
    setup()
    const { wrapper } = await open(path)

    const found = bar(wrapper, view)
    for (const testId of [
      'task-filter-project-30',
      'task-filter-project-31',
      'task-filter-type-50',
      'task-filter-type-51',
      'task-filter-assignee-7',
      'task-filter-assignee-8',
      'task-filter-status-todo',
      'task-filter-status-in_progress',
      'task-filter-status-done',
    ]) {
      expect(found.find(`[data-testid="${testId}"]`).exists(), testId).toBe(true)
    }
  })

  it('starts with no filter: the first requests carry no filter parameter', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')

    expect(checkedIds(wrapper, 'view-backlog')).toEqual([])
    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({})
  })

  it('still works when the choices cannot be loaded', async () => {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
    installBacklogBackend({ teams: [ALPHA, BETA], backlogs: { [ALPHA.id]: alphaBacklog() } })
    const { wrapper } = await open('/backlog')

    expect(bar(wrapper, 'view-backlog').exists()).toBe(true)
    expect(bar(wrapper, 'view-backlog').find('[data-testid="task-filter-status-todo"]').exists()).toBe(true)
    expect(backlogRowIds(wrapper)).toEqual([103, 101, 104, 102])
  })
})

/**
 * TASK 157 (decision recorded in Kanbai.md §15): the backlog and the Kanban are limited to the
 * selected team, so the team filter has no effect there and is not offered. On the closed sprints
 * (and the meeting view they link to), the team filter reads the current team of the task, which
 * may have moved after the sprint: it offers every team, archived ones included
 * (GET /api/teams?includeArchived=true).
 */
describe('TASK 157: the team filter is only offered where it has an effect', () => {
  it.each([
    ['/backlog', 'view-backlog'],
    ['/kanban', 'view-kanban'],
  ])('does not offer the team filter on %s', async (path, view) => {
    setup()
    const { wrapper } = await open(path)

    const found = bar(wrapper, view)
    expect(found.find('[data-testid="task-filter-group-project"]').exists()).toBe(true)
    expect(found.find('[data-testid="task-filter-group-team"]').exists()).toBe(false)
    expect(found.find('[data-testid^="task-filter-team-"]').exists()).toBe(false)
  })

  it('offers every team, archived ones included, on the closed sprints', async () => {
    const { account } = setup()
    const { wrapper } = await open('/sprints/closed')

    const group = bar(wrapper, 'view-closed-sprints').get('[data-testid="task-filter-group-team"]')
    expect(group.find('[data-testid="task-filter-team-1"]').exists()).toBe(true)
    expect(group.find('[data-testid="task-filter-team-2"]').exists()).toBe(true)
    expect(group.find('[data-testid="task-filter-team-3"]').exists()).toBe(true)
    expect(group.text()).toContain('Équipe Gamma')
    expect(account.calls.some((call) => call.method === 'GET' && call.url === '/api/teams?includeArchived=true')).toBe(true)
  })

  it('sends the selected team to the closed sprint', async () => {
    const { closed } = setup()
    const { wrapper } = await open('/sprints/closed')

    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()
    await toggle(wrapper, 'view-closed-sprints', 'task-filter-team-3')

    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({ team: ['3'] })
  })
})

describe('TASK 103: backlog filters', () => {
  it('reloads the backlog with the selected filter', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-project-31')

    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({ project: ['31'] })
    expect(backlogRowIds(wrapper)).toEqual([101, 104])
  })

  it('accepts several values for one filter (ORed)', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-assignee-8')
    await toggle(wrapper, 'view-backlog', 'task-filter-assignee-7')

    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({ assignee: ['8', '7'] })
    expect(backlogRowIds(wrapper)).toEqual([101, 104, 102])
    expect(isChecked(wrapper, 'view-backlog', 'task-filter-assignee-7')).toBe(true)
    expect(isChecked(wrapper, 'view-backlog', 'task-filter-assignee-8')).toBe(true)
  })

  it('combines the filters (ANDed)', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-project-31')
    await toggle(wrapper, 'view-backlog', 'task-filter-type-50')
    await toggle(wrapper, 'view-backlog', 'task-filter-status-todo')

    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({
      project: ['31'],
      type: ['50'],
      status: ['todo'],
    })
    expect(backlogRowIds(wrapper)).toEqual([104])
  })

  it('keeps the backlog flags next to the filters', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')

    await wrapper.get('[data-testid="view-backlog"] [data-testid="backlog-include-done"]').setValue(true)
    await settle()
    await toggle(wrapper, 'view-backlog', 'task-filter-status-done')

    const query = lastQuery(backlog.calls, BACKLOG_PATH)
    expect(query.get('includeDone')).toBe('true')
    expect(query.getAll('status')).toEqual(['done'])
    expect(backlogRowIds(wrapper)).toEqual([110])
  })

  it('removes a value when its box is unchecked, and resets every filter', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-type-51')
    await toggle(wrapper, 'view-backlog', 'task-filter-project-30')
    await toggle(wrapper, 'view-backlog', 'task-filter-type-51')
    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({ project: ['30'] })

    await bar(wrapper, 'view-backlog').get('[data-testid="task-filter-reset"]').trigger('click')
    await settle()

    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({})
    expect(checkedIds(wrapper, 'view-backlog')).toEqual([])
    expect(backlogRowIds(wrapper)).toEqual([103, 101, 104, 102])
  })

  it('never changes the real order of the backlog nor its data', async () => {
    const { backlog, kanban, closed, account } = setup()
    const before = alphaBacklog().map((task) => [task.id, task.backlogPosition])
    const { wrapper } = await open('/backlog')
    const initialOrder = backlogRowIds(wrapper)

    await toggle(wrapper, 'view-backlog', 'task-filter-project-30')
    // Shown tasks stay in the backlog order (positions -5 then 9), never re-sorted.
    expect(backlogRowIds(wrapper)).toEqual([103, 102])
    await toggle(wrapper, 'view-backlog', 'task-filter-status-in_progress')
    await toggle(wrapper, 'view-backlog', 'task-filter-project-30')
    expect(backlogRowIds(wrapper)).toEqual([101])
    await bar(wrapper, 'view-backlog').get('[data-testid="task-filter-reset"]').trigger('click')
    await settle()

    expect(backlogRowIds(wrapper)).toEqual(initialOrder)
    expect(writes(backlog.calls, kanban.calls, closed.calls, account.calls)).toEqual([])
    expect(backlog.backend.backlogs[ALPHA.id].map((task) => [task.id, task.backlogPosition])).toEqual(before)
  })
})

describe('TASK 103: Kanban filters', () => {
  it('reloads the Kanban with several values and combined filters', async () => {
    const { kanban } = setup()
    const { wrapper } = await open('/kanban')
    expect(kanbanCardIds(wrapper).sort()).toEqual([10, 11, 12, 13])

    await toggle(wrapper, 'view-kanban', 'task-filter-status-todo')
    await toggle(wrapper, 'view-kanban', 'task-filter-status-in_progress')
    expect(filterParams(lastQuery(kanban.calls, KANBAN_PATH))).toEqual({ status: ['todo', 'in_progress'] })
    expect(kanbanCardIds(wrapper).sort()).toEqual([10, 11, 13])

    await toggle(wrapper, 'view-kanban', 'task-filter-project-31')
    expect(filterParams(lastQuery(kanban.calls, KANBAN_PATH))).toEqual({
      project: ['31'],
      status: ['todo', 'in_progress'],
    })
    expect(kanbanCardIds(wrapper).sort()).toEqual([11, 13])
  })

  it('keeps the three columns while filtering', async () => {
    setup()
    const { wrapper } = await open('/kanban')

    await toggle(wrapper, 'view-kanban', 'task-filter-assignee-7')

    expect(
      wrapper.findAll('[data-testid="view-kanban"] [data-testid="kanban-column"]').map((c) => c.attributes('data-status')),
    ).toEqual(['todo', 'in_progress', 'done'])
    expect(kanbanCardIds(wrapper)).toEqual([11])
  })
})

describe('TASK 103: closed sprint filters', () => {
  it('reloads the opened sprint with the filters', async () => {
    const { closed } = setup()
    const { wrapper } = await open('/sprints/closed')
    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()
    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({})

    await toggle(wrapper, 'view-closed-sprints', 'task-filter-project-30')
    await toggle(wrapper, 'view-closed-sprints', 'task-filter-status-done')
    await toggle(wrapper, 'view-closed-sprints', 'task-filter-status-todo')

    const call = [...closed.calls].reverse().find((c) => SPRINT_PATH.test(c.url.split('?')[0]))!
    expect(call.url.split('?')[0]).toBe('/api/sprints/21')
    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({ project: ['30'], status: ['done', 'todo'] })
    expect(wrapper.find('[data-testid="closed-sprint"]').exists()).toBe(true)
  })

  it('opens a sprint with the filters already selected', async () => {
    const { closed } = setup()
    const { wrapper } = await open('/sprints/closed')

    await toggle(wrapper, 'view-closed-sprints', 'task-filter-assignee-8')
    await toggle(wrapper, 'view-closed-sprints', 'task-filter-type-51')
    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()

    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({ type: ['51'], assignee: ['8'] })
    expect(writes(closed.calls)).toEqual([])
  })
})

describe('TASK 103: one filter state per view, kept for the session', () => {
  it('keeps the filters of each view apart and restores them when coming back', async () => {
    const { backlog, kanban, closed } = setup()
    const { wrapper, router } = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-project-31')
    await toggle(wrapper, 'view-backlog', 'task-filter-type-51')

    // The Kanban does not see the backlog filters.
    await go(router, '/kanban')
    expect(checkedIds(wrapper, 'view-kanban')).toEqual([])
    expect(filterParams(lastQuery(kanban.calls, KANBAN_PATH))).toEqual({})
    await toggle(wrapper, 'view-kanban', 'task-filter-status-done')

    // Nor do the closed sprints.
    await go(router, '/sprints/closed')
    expect(checkedIds(wrapper, 'view-closed-sprints')).toEqual([])
    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()
    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({})
    await toggle(wrapper, 'view-closed-sprints', 'task-filter-team-2')

    // Back on the backlog: its own filters, untouched by the other views.
    await go(router, '/backlog')
    expect(checkedIds(wrapper, 'view-backlog').sort()).toEqual(['task-filter-project-31', 'task-filter-type-51'])
    expect(filterParams(lastQuery(backlog.calls, BACKLOG_PATH))).toEqual({ project: ['31'], type: ['51'] })
    expect(backlogRowIds(wrapper)).toEqual([101])

    // Back on the Kanban: its own filter.
    await go(router, '/kanban')
    expect(checkedIds(wrapper, 'view-kanban')).toEqual(['task-filter-status-done'])
    expect(filterParams(lastQuery(kanban.calls, KANBAN_PATH))).toEqual({ status: ['done'] })
    expect(kanbanCardIds(wrapper)).toEqual([12])

    // Back on the closed sprints: its own filter.
    await go(router, '/sprints/closed')
    expect(checkedIds(wrapper, 'view-closed-sprints')).toEqual(['task-filter-team-2'])
  })

  it('stores the state of each view in the session store', async () => {
    setup()
    const { wrapper, router } = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-assignee-7')
    await go(router, '/kanban')
    await toggle(wrapper, 'view-kanban', 'task-filter-project-30')

    expect(sessionViewFilters.get('backlog').assigneeIds).toEqual([7])
    expect(sessionViewFilters.get('backlog').projectIds).toEqual([])
    expect(sessionViewFilters.get('kanban').projectIds).toEqual([30])
    expect(sessionViewFilters.get('kanban').assigneeIds).toEqual([])
    expect(sessionViewFilters.get('closed-sprints')).toEqual({
      projectIds: [],
      typeIds: [],
      assigneeIds: [],
      teamIds: [],
      statuses: [],
    })
  })
})
