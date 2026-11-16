import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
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
import { emptyTaskFilters, sessionViewFilters } from '../api/taskFilters'
import type { RecordedCall } from '../testing/fakeAccountBackend'

/**
 * TASK 158: the choices of the filter bar fit the view.
 *
 * - Closed sprints: the global listings (active projects, types not deleted, developers, teams)
 *   are completed with the values present in the tasks of the opened sprint: an archived project,
 *   a deleted type or a deactivated developer of a closed sprint can be filtered on. A value seen
 *   once stays offered while the view lives (filtering the sprint never makes it vanish).
 * - A selected value missing from the choices (e.g. restored from sessionStorage, TASK 139, with an
 *   id that no longer exists) is still shown in its group, checked, and unchecking it removes it
 *   (same `task-filter-<group>-<id>` checkbox, its label holds the id).
 * - The backlog and the Kanban do not offer the team filter (TASK 157): a restored team value is
 *   ignored there (never sent, since it could not be removed).
 * - Backlog: checking the Done status shows the Done tasks: while it is checked, the request
 *   carries includeDone=true and the "Afficher les tâches terminées" box is shown checked and
 *   disabled; unchecking Done gives the box back its own value.
 */

const WEBSITE = { id: 31, name: 'Website' }
const KANBAI = { id: 30, name: 'Kanbai' }
const LEGACY = { id: 32, name: 'Ancien projet' } // archived: not in GET /api/projects
const FEATURE = { id: 50, name: 'Feature' }
const BUG = { id: 51, name: 'Bug' }
const SPIKE = { id: 52, name: 'Spike' } // deleted type: not in GET /api/task-types
const ALICE = { id: 7, name: 'Alice Martin', avatar: null }
const BOB = { id: 9, name: 'Bob Parti', avatar: null } // deactivated developer, not listed here

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

function alphaBacklog() {
  return [
    backlogTask(103, ALPHA, { title: 'C top', backlogPosition: -5, project: KANBAI, type: FEATURE }),
    backlogTask(101, ALPHA, { title: 'A second', backlogPosition: 2, project: WEBSITE, type: BUG, status: 'in_progress' }),
    backlogTask(110, ALPHA, { title: 'Done task', backlogPosition: 6, project: WEBSITE, type: BUG, status: 'done' }),
    backlogTask(102, ALPHA, { title: 'B last', backlogPosition: 9, project: KANBAI, type: BUG }),
  ]
}

function setup() {
  const account = installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  const backlog = installBacklogBackend({ teams: [ALPHA, BETA], backlogs: { [ALPHA.id]: alphaBacklog(), [BETA.id]: [] } })
  const kanban = installKanbanBackend({
    boards: {
      [ALPHA.id]: {
        team: ALPHA,
        sprint: SPRINT,
        items: [
          kanbanItem(10, { title: 'Specs', team: ALPHA, status: 'todo', backlogPosition: 2, project: KANBAI, type: FEATURE }),
          kanbanItem(11, { title: 'Login', team: ALPHA, status: 'todo', backlogPosition: 3, project: WEBSITE, type: BUG }),
        ],
      },
    },
  })
  const closed = installClosedSprintBackend({
    lists: { [ALPHA.id]: [closedSprintSummary(21, { name: 'Sprint 21' })] },
    sprints: {
      21: closedSprintDetail(21, [
        closedSprintItem(5, { task: { title: 'Current', project: KANBAI, type: FEATURE, assignees: [ALICE] } }),
        // TASK 168: the type filter reads the type at entry of the participation.
        closedSprintItem(6, { task: { title: 'Old one', project: LEGACY, type: SPIKE, assignees: [BOB] }, occurrence: { typeAtEntry: SPIKE } }),
      ]),
    },
  })
  const options = installTaskFilterOptionsBackend({
    projects: [KANBAI, WEBSITE],
    types: [BUG, FEATURE],
    developers: [{ id: ALICE.id, name: ALICE.name }],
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

async function open(path: string): Promise<VueWrapper> {
  const app = await mountApp(path)
  mounted.push(app.wrapper)
  await settle()
  return app.wrapper
}

function bar(wrapper: VueWrapper, view: string) {
  return wrapper.get(`[data-testid="${view}"] [data-testid="task-filter-bar"]`) as DOMWrapper<Element>
}

function checkbox(wrapper: VueWrapper, view: string, testId: string) {
  return bar(wrapper, view).get(`[data-testid="${testId}"]`)
}

function isChecked(wrapper: VueWrapper, view: string, testId: string): boolean {
  return (checkbox(wrapper, view, testId).element as HTMLInputElement).checked
}

async function toggle(wrapper: VueWrapper, view: string, testId: string): Promise<void> {
  await checkbox(wrapper, view, testId).trigger('click')
  await settle()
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

/** The label (checkbox + text) of a choice. */
function choiceText(wrapper: VueWrapper, view: string, testId: string): string {
  const input = checkbox(wrapper, view, testId).element
  return (input.closest('label') ?? input.parentElement)!.textContent ?? ''
}

const BACKLOG_PATH = /^\/api\/teams\/\d+\/backlog$/
const KANBAN_PATH = /^\/api\/teams\/\d+\/kanban$/
const SPRINT_PATH = /^\/api\/sprints\/\d+$/

function backlogRowIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid="view-backlog"] [data-testid="backlog-task"]')
    .map((row) => Number(row.attributes('data-task-id')))
}

async function openSprint21(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
  await settle()
}

describe('TASK 158: the closed sprints offer the values of the opened sprint', () => {
  it('offers the archived project, the deleted type and the deactivated developer of a closed sprint', async () => {
    setup()
    const wrapper = await open('/sprints/closed')
    await openSprint21(wrapper)

    const view = 'view-closed-sprints'
    expect(bar(wrapper, view).get('[data-testid="task-filter-group-project"]').find('[data-testid="task-filter-project-32"]').exists()).toBe(true)
    expect(choiceText(wrapper, view, 'task-filter-project-32')).toContain('Ancien projet')
    expect(choiceText(wrapper, view, 'task-filter-type-52')).toContain('Spike')
    expect(choiceText(wrapper, view, 'task-filter-assignee-9')).toContain('Bob Parti')
    // The global choices are still there, once each.
    expect(bar(wrapper, view).findAll('[data-testid="task-filter-project-30"]')).toHaveLength(1)
    expect(bar(wrapper, view).find('[data-testid="task-filter-project-31"]').exists()).toBe(true)
    expect(bar(wrapper, view).findAll('[data-testid="task-filter-assignee-7"]')).toHaveLength(1)
  })

  it('filters the sprint on the archived project, which stays offered and checked', async () => {
    const { closed } = setup()
    const wrapper = await open('/sprints/closed')
    await openSprint21(wrapper)
    // The API answers with the tasks of the archived project only.
    closed.backend.sprints[21] = closedSprintDetail(21, [
      closedSprintItem(6, { task: { title: 'Old one', project: LEGACY, type: SPIKE, assignees: [BOB] }, occurrence: { typeAtEntry: SPIKE } }),
    ])

    await toggle(wrapper, 'view-closed-sprints', 'task-filter-project-32')

    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({ project: ['32'] })
    expect(isChecked(wrapper, 'view-closed-sprints', 'task-filter-project-32')).toBe(true)
    expect(choiceText(wrapper, 'view-closed-sprints', 'task-filter-project-32')).toContain('Ancien projet')
  })
})

describe('TASK 158: a restored value missing from the choices stays visible and removable', () => {
  it.each([
    ['/backlog', 'view-backlog', 'backlog', BACKLOG_PATH],
    ['/kanban', 'view-kanban', 'kanban', KANBAN_PATH],
  ] as const)('shows the unknown restored project on %s and removes it when unchecked', async (path, view, key, pattern) => {
    const backends = setup()
    sessionViewFilters.set(key, { ...emptyTaskFilters(), projectIds: [99] })
    const wrapper = await open(path)
    const calls = view === 'view-backlog' ? backends.backlog.calls : backends.kanban.calls

    expect(filterParams(lastQuery(calls, pattern))).toEqual({ project: ['99'] })
    const group = bar(wrapper, view).get('[data-testid="task-filter-group-project"]')
    expect(group.find('[data-testid="task-filter-project-99"]').exists()).toBe(true)
    expect(isChecked(wrapper, view, 'task-filter-project-99')).toBe(true)
    expect(choiceText(wrapper, view, 'task-filter-project-99')).toContain('99')

    await toggle(wrapper, view, 'task-filter-project-99')

    expect(filterParams(lastQuery(calls, pattern))).toEqual({})
    expect(bar(wrapper, view).find('[data-testid="task-filter-project-99"]').exists()).toBe(false)
    expect(sessionViewFilters.get(key).projectIds).toEqual([])
  })

  it('shows an unknown restored team on the closed sprints and removes it', async () => {
    const { closed } = setup()
    sessionViewFilters.set('closed-sprints', { ...emptyTaskFilters(), teamIds: [77] })
    const wrapper = await open('/sprints/closed')
    await openSprint21(wrapper)

    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({ team: ['77'] })
    expect(isChecked(wrapper, 'view-closed-sprints', 'task-filter-team-77')).toBe(true)

    await toggle(wrapper, 'view-closed-sprints', 'task-filter-team-77')

    expect(filterParams(lastQuery(closed.calls, SPRINT_PATH))).toEqual({})
    expect(bar(wrapper, 'view-closed-sprints').find('[data-testid="task-filter-team-77"]').exists()).toBe(false)
  })

  it.each([
    ['/backlog', 'view-backlog', 'backlog', BACKLOG_PATH],
    ['/kanban', 'view-kanban', 'kanban', KANBAN_PATH],
  ] as const)('ignores a restored team filter on %s, where the team filter is not offered', async (path, view, key, pattern) => {
    const backends = setup()
    sessionViewFilters.set(key, { ...emptyTaskFilters(), teamIds: [2] })
    const wrapper = await open(path)
    const calls = view === 'view-backlog' ? backends.backlog.calls : backends.kanban.calls

    expect(filterParams(lastQuery(calls, pattern))).toEqual({})
    expect(bar(wrapper, view).find('[data-testid^="task-filter-team-"]').exists()).toBe(false)
    expect(bar(wrapper, view).get('[data-testid="task-filter-reset"]').attributes('disabled')).toBeDefined()
  })
})

describe('TASK 158: the Done status on the backlog shows the Done tasks', () => {
  function includeDoneBox(wrapper: VueWrapper): HTMLInputElement {
    return wrapper.get('[data-testid="view-backlog"] [data-testid="backlog-include-done"]').element as HTMLInputElement
  }

  it('includes the Done tasks while the Done status is checked', async () => {
    const { backlog } = setup()
    const wrapper = await open('/backlog')
    expect(includeDoneBox(wrapper).checked).toBe(false)

    await toggle(wrapper, 'view-backlog', 'task-filter-status-done')

    const query = lastQuery(backlog.calls, BACKLOG_PATH)
    expect(query.get('includeDone')).toBe('true')
    expect(query.getAll('status')).toEqual(['done'])
    expect(backlogRowIds(wrapper)).toEqual([110])
    expect(includeDoneBox(wrapper).checked).toBe(true)
    expect(includeDoneBox(wrapper).disabled).toBe(true)
  })

  it('gives the box back its own value when the Done status is unchecked', async () => {
    const { backlog } = setup()
    const wrapper = await open('/backlog')

    await toggle(wrapper, 'view-backlog', 'task-filter-status-done')
    await toggle(wrapper, 'view-backlog', 'task-filter-status-done')

    expect(lastQuery(backlog.calls, BACKLOG_PATH).get('includeDone')).not.toBe('true')
    expect(backlogRowIds(wrapper)).toEqual([103, 101, 102])
    expect(includeDoneBox(wrapper).checked).toBe(false)
    expect(includeDoneBox(wrapper).disabled).toBe(false)
  })

  it('shows the Done tasks of a restored Done status', async () => {
    const { backlog } = setup()
    sessionViewFilters.set('backlog', { ...emptyTaskFilters(), statuses: ['done'] })
    const wrapper = await open('/backlog')

    expect(lastQuery(backlog.calls, BACKLOG_PATH).get('includeDone')).toBe('true')
    expect(backlogRowIds(wrapper)).toEqual([110])
  })
})
