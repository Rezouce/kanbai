import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam, type RecordedCall } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend, type FakeSprintStartBackend } from '../testing/fakeSprintStartBackend'

/**
 * TASK 100 (TASK 051 on the screen): adding a task of the backlog to the active sprint of its
 * team, from the backlog screen (/backlog). Fake API: src/testing/fakeSprintStartBackend.ts
 * (POST /api/teams/{id}/active-sprint/tasks; the team has an active sprint when its option of
 * GET /api/sprints/team-options has hasActiveSprint).
 *
 * Contract (inside data-testid="view-backlog"):
 * - The view knows whether the team of the backlog has an active sprint from
 *   GET /api/sprints/team-options (hasActiveSprint of that team).
 * - When it has one, each backlog row (`backlog-task`) of a task Ready for work, not blocked, not
 *   Done and not already in the active sprint has a button `backlog-add-to-sprint` (« Ajouter une
 *   tâche » / « Ajouter au sprint »); other rows have none. Without active sprint, no row has it.
 * - A click POSTs /api/teams/{teamId}/active-sprint/tasks {"taskId"} (addTaskToActiveSprint),
 *   then shows `backlog-sprint-add-message` mentioning the task and « Not planned », and reloads
 *   the backlog (the task, now in the active sprint, leaves it by default).
 * - A refusal of the server (type/team rules checked again server-side, e.g. missing required
 *   story points) shows the API message in `backlog-sprint-add-error`; the task stays.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

/** Alpha: 401 R, 402 R blocked, 403 not ready, 404 R, 405 R already in the active sprint. */
function setup(overrides: Partial<FakeSprintStartBackend> = {}, activeSprint = true): { backend: FakeSprintStartBackend; calls: RecordedCall[] } {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const backlogs = {
    [ALPHA.id]: [
      backlogTask(401, ALPHA, { title: 'Ready task', backlogPosition: 0, readyForWork: true, storyPoints: 3 }),
      backlogTask(402, ALPHA, { title: 'Blocked task', backlogPosition: 10, readyForWork: true, blocked: true, storyPoints: 2 }),
      backlogTask(403, ALPHA, { title: 'Not ready task', backlogPosition: 20, readyForWork: false }),
      backlogTask(404, ALPHA, { title: 'Other ready task', backlogPosition: 30, readyForWork: true, storyPoints: 1 }),
      backlogTask(405, ALPHA, { title: 'Sprint task', backlogPosition: 40, readyForWork: true, storyPoints: 1, inActiveSprint: true, status: 'in_progress' }),
    ],
  }
  installBacklogBackend({ teams: [ALPHA], backlogs })
  return installSprintStartBackend({
    teams: [ALPHA],
    teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: activeSprint }],
    backlogs,
    ...overrides,
  })
}

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

async function openBacklog(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  return wrapper
}

function view(wrapper: VueWrapper): DOMWrapper<Element> {
  return wrapper.find('[data-testid="view-backlog"]')
}

function row(wrapper: VueWrapper, taskId: number): DOMWrapper<Element> {
  return view(wrapper).find(`[data-testid="backlog-task"][data-task-id="${taskId}"]`)
}

function rowsWithAddButton(wrapper: VueWrapper): number[] {
  return view(wrapper)
    .findAll('[data-testid="backlog-task"]')
    .filter((r) => r.find('[data-testid="backlog-add-to-sprint"]').exists())
    .map((r) => Number(r.attributes('data-task-id')))
}

function additionCalls(calls: RecordedCall[]): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/active-sprint/tasks`)
}

describe('BacklogView: adding a task to the active sprint (TASK 100)', () => {
  it('offers the action only on Ready for work, unblocked tasks', async () => {
    setup()
    const wrapper = await openBacklog()

    expect(rowsWithAddButton(wrapper)).toEqual([401, 404])
    expect(row(wrapper, 401).find('[data-testid="backlog-add-to-sprint"]').text()).toContain('Ajouter')
  })

  it('never offers it on a task already in the active sprint', async () => {
    setup()
    const wrapper = await openBacklog()

    expect(row(wrapper, 405).exists()).toBe(true)
    expect(row(wrapper, 405).find('[data-testid="backlog-task-in-sprint"]').exists()).toBe(true)
    expect(row(wrapper, 405).find('[data-testid="backlog-add-to-sprint"]').exists()).toBe(false)
    expect(rowsWithAddButton(wrapper)).toEqual([401, 404])
  })

  it('offers nothing when the team has no active sprint', async () => {
    setup({}, false)
    const wrapper = await openBacklog()

    expect(view(wrapper).findAll('[data-testid="backlog-task"]').length).toBeGreaterThan(0)
    expect(rowsWithAddButton(wrapper)).toEqual([])
  })

  it('adds the task to the active sprint as Not planned and reloads the backlog', async () => {
    const { calls } = setup()
    const wrapper = await openBacklog()

    await row(wrapper, 401).find('[data-testid="backlog-add-to-sprint"]').trigger('click')
    await settle()

    expect(additionCalls(calls)).toHaveLength(1)
    expect(additionCalls(calls)[0].body).toEqual({ taskId: 401 })
    const message = view(wrapper).find('[data-testid="backlog-sprint-add-message"]')
    expect(message.exists()).toBe(true)
    expect(message.text()).toContain('Ready task')
    expect(message.text()).toContain('Not planned')
    expect(view(wrapper).find('[data-testid="backlog-sprint-add-error"]').exists()).toBe(false)
    // The task stays in the backlog, now marked « Dans le sprint » and without the add button.
    expect(row(wrapper, 401).exists()).toBe(true)
    expect(row(wrapper, 401).find('[data-testid="backlog-task-in-sprint"]').text()).toBe('Dans le sprint')
    expect(rowsWithAddButton(wrapper)).toEqual([404])
  })

  it('shows the refusal of the server (type/team rules checked again) and keeps the task', async () => {
    const { calls } = setup({
      additionRefusals: {
        404: { error: 'Story points are required for this type in this team.', violation: 'missing_required_story_points' },
      },
    })
    const wrapper = await openBacklog()

    await row(wrapper, 404).find('[data-testid="backlog-add-to-sprint"]').trigger('click')
    await settle()

    expect(additionCalls(calls)).toHaveLength(1)
    const error = view(wrapper).find('[data-testid="backlog-sprint-add-error"]')
    expect(error.exists()).toBe(true)
    // TASK 188: the violation is shown in French with the task title.
    expect(error.text()).toBe('La tâche « Other ready task » doit avoir des story points pour entrer dans un sprint.')
    expect(view(wrapper).find('[data-testid="backlog-sprint-add-message"]').exists()).toBe(false)
    expect(row(wrapper, 404).exists()).toBe(true)
  })
})
