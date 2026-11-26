import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import type { Router } from 'vue-router'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'

/**
 * TASK 092: backlog screen of the selected team (/backlog). Fake API:
 * src/testing/fakeBacklogBackend.ts (GET /api/teams/{id}/backlog, honouring includeDone,
 * includeInActiveSprint and the filters like src/Service/Task/Backlog.php) on top of
 * fakeAccountBackend (shell: GET /api/me/preferences = team kept across logins,
 * PUT /api/me/selected-team, GET /api/teams).
 *
 * DOM contract (inside data-testid="view-backlog"):
 * - one `backlog-task` row per task (data-task-id = task id), in the order of the API response
 *   (backlogPosition ASC: first row = highest priority); the view never re-sorts the rows;
 * - each row shows `backlog-task-title`, `backlog-task-project` (project name),
 *   `backlog-task-type` (type name), `backlog-task-assignees` (assignee names),
 *   `backlog-task-story-points` (the value, nothing when null), `backlog-task-status`
 *   ("To do", "In progress", "Done"). The Ready for work and Blocked tags are TASK 094;
 * - checkbox `backlog-include-done` (unchecked by default): shows the Done tasks
 *   (includeDone=true);
 * - the tasks in an active sprint are always listed (includeInActiveSprint=true), at their
 *   backlog position, with a `backlog-task-in-sprint` pill "Dans le sprint"; no checkbox hides them;
 * - clicking a row (its title) opens the task detail at /tasks/{id} (TASK 106).
 * The list follows the team selected in the header (`team-switcher`); that team is kept for the
 * next login (PUT /api/me/selected-team, read back from GET /api/me/preferences).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }

const ALICE = { id: 7, name: 'Alice Martin', avatar: null }
const CAROL = { id: 8, name: 'Carol Durand', avatar: null }

/** Alpha backlog: ids, titles and positions deliberately in different orders. */
function alphaBacklog() {
  return [
    backlogTask(103, ALPHA, { title: 'C top priority', backlogPosition: -5 }),
    backlogTask(101, ALPHA, {
      title: 'A second',
      backlogPosition: 2,
      project: { id: 31, name: 'Website' },
      type: { id: 51, name: 'Bug' },
      assignees: [ALICE, CAROL],
      storyPoints: 5,
      status: 'in_progress',
    }),
    backlogTask(110, ALPHA, { title: 'Done task', backlogPosition: 3, status: 'done' }),
    backlogTask(111, ALPHA, { title: 'Sprint task', backlogPosition: 4, inActiveSprint: true }),
    backlogTask(102, ALPHA, { title: 'B last', backlogPosition: 9 }),
  ]
}

function setup(selectedTeamId: number | null = ALPHA.id) {
  const account = installAccountBackend({ selectedTeamId, teams: [ALPHA, BETA] })
  const backlog = installBacklogBackend({
    teams: [ALPHA, BETA],
    backlogs: {
      [ALPHA.id]: alphaBacklog(),
      [BETA.id]: [
        backlogTask(201, BETA, { title: 'Beta second', backlogPosition: 1 }),
        backlogTask(200, BETA, { title: 'Beta first', backlogPosition: 0 }),
      ],
    },
  })
  return { account, backlog }
}

const mounted: VueWrapper[] = []

async function openBacklog(): Promise<{ wrapper: VueWrapper; router: Router }> {
  const app = await mountApp('/backlog')
  mounted.push(app.wrapper)
  await flushPromises()
  return app
}

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

function rows(wrapper: VueWrapper) {
  return wrapper.findAll('[data-testid="view-backlog"] [data-testid="backlog-task"]')
}

function rowIds(wrapper: VueWrapper): number[] {
  return rows(wrapper).map((row) => Number(row.attributes('data-task-id')))
}

function row(wrapper: VueWrapper, taskId: number) {
  const found = rows(wrapper).find((r) => Number(r.attributes('data-task-id')) === taskId)
  expect(found, `row of task ${taskId}`).toBeDefined()
  return found!
}

function cell(wrapper: VueWrapper, taskId: number, name: string): string {
  return row(wrapper, taskId).get(`[data-testid="backlog-task-${name}"]`).text().trim()
}

function backlogUrls(calls: { url: string }[]): URL[] {
  return calls.map((call) => new URL(call.url, 'http://localhost'))
}

async function check(wrapper: VueWrapper, testId: string, checked: boolean): Promise<void> {
  const box = wrapper.get(`[data-testid="view-backlog"] [data-testid="${testId}"]`)
  expect((box.element as HTMLInputElement).type).toBe('checkbox')
  await box.setValue(checked)
  await settle()
}

async function switchTeam(wrapper: VueWrapper, teamId: number): Promise<void> {
  await wrapper.get('[data-testid="team-switcher"]').setValue(String(teamId))
  await settle()
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TASK 092: backlog of the selected team', () => {
  it('requests the backlog of the team selected in the header only', async () => {
    const { backlog } = setup(ALPHA.id)
    await openBacklog()

    const paths = backlogUrls(backlog.calls).map((url) => url.pathname)
    expect(paths.length).toBeGreaterThan(0)
    expect(new Set(paths)).toEqual(new Set([`/api/teams/${ALPHA.id}/backlog`]))
  })

  it('lists only the tasks of the selected team', async () => {
    setup(ALPHA.id)
    const { wrapper } = await openBacklog()

    expect(rowIds(wrapper)).toEqual([103, 101, 111, 102])
    expect(rowIds(wrapper)).not.toContain(200)
    expect(rowIds(wrapper)).not.toContain(201)
  })

  it('shows the backlog of the new team when the header team changes', async () => {
    const { backlog } = setup(ALPHA.id)
    const { wrapper } = await openBacklog()

    await switchTeam(wrapper, BETA.id)

    expect(rowIds(wrapper)).toEqual([200, 201])
    const last = backlogUrls(backlog.calls).at(-1)!
    expect(last.pathname).toBe(`/api/teams/${BETA.id}/backlog`)
  })

  it('lists nothing and requests no backlog when no team is selected', async () => {
    const { backlog } = setup(null)
    const { wrapper } = await openBacklog()

    expect(rows(wrapper)).toHaveLength(0)
    expect(backlog.calls).toHaveLength(0)
  })

  it('keeps the selected team for the next login', async () => {
    const { account } = setup(ALPHA.id)
    const first = await openBacklog()
    await switchTeam(first.wrapper, BETA.id)

    expect(account.backend.selectedTeamId).toBe(BETA.id)
    first.wrapper.unmount()
    mounted.splice(mounted.indexOf(first.wrapper), 1)

    // Next login: a fresh application reads the kept team back from the API.
    const second = await openBacklog()
    expect(second.wrapper.get('[data-testid="selected-team"]').text()).toBe(BETA.name)
    expect(rowIds(second.wrapper)).toEqual([200, 201])
  })
})

describe('TASK 092: order of the backlog', () => {
  it('orders the tasks by backlog position, the first row being the highest priority', async () => {
    setup()
    const { wrapper } = await openBacklog()

    // Positions -5, 2, 4, 9: neither the id order (101, 102, 103, 111) nor the title order.
    expect(rowIds(wrapper)).toEqual([103, 101, 111, 102])
    expect(cell(wrapper, rowIds(wrapper)[0], 'title')).toBe('C top priority')
  })

  it('keeps the shown tasks at their real position when hidden ones are displayed', async () => {
    setup()
    const { wrapper } = await openBacklog()

    await check(wrapper, 'backlog-include-done', true)

    expect(rowIds(wrapper)).toEqual([103, 101, 110, 111, 102])
  })

  it('never re-sorts the rows: they follow the order returned by the API', async () => {
    const { backlog } = setup()
    // The API applies the filters without touching the order: the view must show it as is.
    backlog.backend.backlogs[ALPHA.id] = [
      backlogTask(5, ALPHA, { title: 'Zulu', backlogPosition: 0, status: 'in_progress', storyPoints: 1 }),
      backlogTask(3, ALPHA, { title: 'Alpha', backlogPosition: 1, status: 'todo', storyPoints: 8 }),
      backlogTask(9, ALPHA, { title: 'Mike', backlogPosition: 2, status: 'todo', storyPoints: 3 }),
    ]
    const { wrapper } = await openBacklog()

    expect(rowIds(wrapper)).toEqual([5, 3, 9])
  })
})

describe('TASK 092: Done tasks hidden by default, active sprint tasks always shown', () => {
  it('requests the backlog without Done tasks but with the active sprint tasks', async () => {
    const { backlog } = setup()
    await openBacklog()

    const first = backlogUrls(backlog.calls)[0]
    expect(first.searchParams.get('includeDone')).toBe('false')
    expect(first.searchParams.get('includeInActiveSprint')).toBe('true')
  })

  it('does not show Done tasks by default', async () => {
    setup()
    const { wrapper } = await openBacklog()

    expect(rowIds(wrapper)).not.toContain(110)
    const included = (testId: string) =>
      (wrapper.get(`[data-testid="view-backlog"] [data-testid="${testId}"]`).element as HTMLInputElement).checked
    expect(included('backlog-include-done')).toBe(false)
  })

  it('shows the Done tasks on request, then hides them again', async () => {
    const { backlog } = setup()
    const { wrapper } = await openBacklog()

    await check(wrapper, 'backlog-include-done', true)
    expect(backlogUrls(backlog.calls).at(-1)!.searchParams.get('includeDone')).toBe('true')
    expect(rowIds(wrapper)).toEqual([103, 101, 110, 111, 102])
    expect(cell(wrapper, 110, 'status')).toBe('Done')

    await check(wrapper, 'backlog-include-done', false)
    expect(rowIds(wrapper)).toEqual([103, 101, 111, 102])
  })

  it('keeps a task in an active sprint listed at its place, marked « Dans le sprint »', async () => {
    setup()
    const { wrapper } = await openBacklog()

    expect(rowIds(wrapper)).toEqual([103, 101, 111, 102])
    const inSprint = (id: number) => row(wrapper, id).find('[data-testid="backlog-task-in-sprint"]')
    expect(inSprint(111).exists()).toBe(true)
    expect(inSprint(111).text()).toBe('Dans le sprint')
    for (const id of [103, 101, 102]) {
      expect(inSprint(id).exists()).toBe(false)
    }
  })

  it('offers no checkbox to hide the tasks of an active sprint', async () => {
    setup()
    const { wrapper } = await openBacklog()

    expect(wrapper.find('[data-testid="view-backlog"] [data-testid="backlog-include-active-sprint"]').exists()).toBe(false)
  })
})

describe('TASK 092: content of a row', () => {
  it('shows the title, project, type, assignees, story points and status', async () => {
    setup()
    const { wrapper } = await openBacklog()

    expect(cell(wrapper, 101, 'title')).toBe('A second')
    expect(cell(wrapper, 101, 'project')).toBe('Website')
    expect(cell(wrapper, 101, 'type')).toBe('Bug')
    const assignees = cell(wrapper, 101, 'assignees')
    expect(assignees).toContain('Alice Martin')
    expect(assignees).toContain('Carol Durand')
    expect(cell(wrapper, 101, 'story-points')).toBe('5')
    expect(cell(wrapper, 101, 'status')).toBe('In progress')
  })

  it('shows nothing for missing story points and no assignee', async () => {
    setup()
    const { wrapper } = await openBacklog()

    expect(cell(wrapper, 103, 'project')).toBe('Kanbai')
    expect(cell(wrapper, 103, 'type')).toBe('Feature')
    expect(cell(wrapper, 103, 'status')).toBe('To do')
    expect(cell(wrapper, 103, 'story-points')).not.toMatch(/null|undefined|NaN/)
    expect(cell(wrapper, 103, 'assignees')).not.toMatch(/null|undefined/)
  })
})

describe('TASK 092: opening a task', () => {
  it('opens the task detail when a row is clicked', async () => {
    setup()
    const { wrapper, router } = await openBacklog()

    await row(wrapper, 101).get('[data-testid="backlog-task-title"]').trigger('click')
    await settle()

    expect(router.currentRoute.value.path).toBe('/tasks/101')
  })
})
