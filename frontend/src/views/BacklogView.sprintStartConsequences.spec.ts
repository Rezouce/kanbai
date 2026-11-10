import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend, type FakeSprintStartBackend } from '../testing/fakeSprintStartBackend'
import type { RecordedCall } from '../testing/fakeAccountBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 111: the sprint start from the backlog screen (/backlog) is confirmed with the
 * consequences (see SprintStartValidation.confirmation.spec.ts for the component contract).
 *
 * Contract of the view:
 * - `sprint-start` opens the ConfirmedAction prompt (`confirm-dialog`) of SprintStartValidation;
 *   nothing is POSTed to /api/teams/{id}/sprints before `confirm-dialog-confirm`.
 * - The view passes to SprintStartValidation the team name, the capacity average (as for
 *   SprintPreparation) and the generated name "Sprint <n> - <team name>", where n = 1 + the
 *   highest number of the closed sprints of GET /api/teams/{id}/sprint-capacity-history
 *   (1 without closed sprint), the same rule as src/Service/Sprint/SprintStart.php.
 * - `confirm-dialog-cancel` sends nothing (no POST at all), keeps the start panel open and the
 *   sprint can still be started afterwards.
 * - On confirmation, the request is the one of TASK 100 (confirmMissingStoryPoints,
 *   confirmCapacityWarning).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const NOW = new Date(2026, 10, 10, 14, 30)

const closedSprint = (number: number, doneStoryPoints: number) => ({
  id: 100 + number,
  number,
  name: `Sprint ${number} - ${ALPHA.name}`,
  startedAt: '2026-10-01T08:00:00.000+00:00',
  endedAt: '2026-10-14T17:00:00.000+00:00',
  doneStoryPoints,
  notPlannedStoryPoints: 0,
})

/** Alpha (top first): 201 R 6sp, 202 R 5sp, 204 R no sp, 203 not ready 3sp. */
function setup(overrides: Partial<FakeSprintStartBackend> = {}): { backend: FakeSprintStartBackend; calls: RecordedCall[] } {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const backlogs = {
    [ALPHA.id]: [
      backlogTask(201, ALPHA, { title: 'Login page', backlogPosition: 0, readyForWork: true, storyPoints: 6 }),
      backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
      backlogTask(204, ALPHA, { title: 'Logout link', backlogPosition: 20, readyForWork: true, storyPoints: null }),
      backlogTask(203, ALPHA, { title: 'Not ready yet', backlogPosition: 30, readyForWork: false, storyPoints: 3 }),
    ],
  }
  installBacklogBackend({ teams: [ALPHA], backlogs })
  return installSprintStartBackend({
    teams: [ALPHA],
    teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: false }],
    backlogs,
    ...overrides,
  })
}

const mounted: VueWrapper[] = []

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
})

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

function view(wrapper: VueWrapper): DOMWrapper<Element> {
  return wrapper.find('[data-testid="view-backlog"]')
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const element = view(wrapper).find(`[data-testid="${testId}"]`)
  expect(element.exists(), testId).toBe(true)
  await element.trigger('click')
  await settle()
}

/** Opens the backlog, chooses Alpha, prepares the tasks up to boundId and reaches the validations. */
async function validating(boundId: number, confirmCapacity = false): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  await click(wrapper, 'sprint-start-open')
  await view(wrapper).find('select[data-testid="sprint-team-select"]').setValue(String(ALPHA.id))
  await settle()
  await click(wrapper, `sprint-task-${boundId}`)
  await click(wrapper, 'sprint-selection-continue')
  if (confirmCapacity) {
    await view(wrapper).find('[data-testid="sprint-capacity-confirm"]').setValue(true)
    await settle()
  }
  await click(wrapper, 'sprint-preparation-continue')
  expect(view(wrapper).find('[data-testid="sprint-start"]').exists()).toBe(true)
  return wrapper
}

function consequences(wrapper: VueWrapper): string[] {
  return view(wrapper)
    .findAll('[data-testid="confirm-dialog-consequence"]')
    .map((line) => line.text())
}

function posts(calls: RecordedCall[]): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST')
}

function startCalls(calls: RecordedCall[]): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/sprints`)
}

describe('BacklogView: confirmation of the sprint start (TASK 111)', () => {
  it('announces the generated name, the tasks, the planned total and the start date before any request', async () => {
    const { calls } = setup({
      averageDoneStoryPoints: { [ALPHA.id]: 11 },
      capacityHistory: { [ALPHA.id]: [closedSprint(3, 12), closedSprint(2, 10)] },
      nextSprintNumber: { [ALPHA.id]: 4 },
    })
    const wrapper = await validating(202)

    await click(wrapper, 'sprint-start')

    expect(view(wrapper).find('[data-testid="confirm-dialog"]').exists()).toBe(true)
    expect(consequences(wrapper)).toEqual(
      consequencesOf('start-sprint', {
        teamName: ALPHA.name,
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 2,
        plannedStoryPoints: 11,
        startsAt: NOW,
      }),
    )
    expect(startCalls(calls)).toEqual([])

    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect(view(wrapper).find('[data-testid="sprint-started-name"]').text()).toContain('Sprint 4 - Équipe Alpha')
  })

  it('names the first sprint of a team without closed sprint "Sprint 1"', async () => {
    setup()
    const wrapper = await validating(202)

    await click(wrapper, 'sprint-start')

    expect(consequences(wrapper).join('\n')).toContain('Sprint 1 - Équipe Alpha')
  })

  it('cancelling sends no request and starts nothing', async () => {
    const { calls } = setup()
    const wrapper = await validating(202)
    const postsBefore = posts(calls).length

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-cancel')

    expect(view(wrapper).find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(posts(calls)).toHaveLength(postsBefore)
    expect(startCalls(calls)).toEqual([])
    expect(view(wrapper).find('[data-testid="sprint-started-name"]').exists()).toBe(false)
    expect(view(wrapper).find('[data-testid="sprint-start-panel"]').exists()).toBe(true)

    // Still possible afterwards, on an explicit confirmation.
    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')
    expect(startCalls(calls)).toHaveLength(1)
  })

  it('lists the tasks without story points with missing-story-points', async () => {
    const { calls } = setup()
    const wrapper = await validating(204)
    await view(wrapper).find('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
    await settle()

    await click(wrapper, 'sprint-start')

    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: ALPHA.name,
        sprintName: 'Sprint 1 - Équipe Alpha',
        taskCount: 3,
        plannedStoryPoints: 11,
        startsAt: NOW,
      }),
      ...consequencesOf('missing-story-points', { taskTitles: ['Logout link'] }),
    ])
    expect(startCalls(calls)).toEqual([])

    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect(startCalls(calls)[0].body).toMatchObject({ confirmMissingStoryPoints: true })
  })

  it('announces the capacity warning with the deviation and sends it only after confirmation', async () => {
    // Planned 6 + 5 = 11 against an average of 20: 45 %.
    const { calls } = setup({
      averageDoneStoryPoints: { [ALPHA.id]: 20 },
      capacityHistory: { [ALPHA.id]: [closedSprint(1, 20)] },
      nextSprintNumber: { [ALPHA.id]: 2 },
    })
    const wrapper = await validating(202, true)

    await click(wrapper, 'sprint-start')

    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: ALPHA.name,
        sprintName: 'Sprint 2 - Équipe Alpha',
        taskCount: 2,
        plannedStoryPoints: 11,
        startsAt: NOW,
      }),
      ...consequencesOf('capacity-warning', { deviationPercent: 45, plannedStoryPoints: 11, averageDoneStoryPoints: 20 }),
    ])
    expect(startCalls(calls)).toEqual([])

    await click(wrapper, 'confirm-dialog-cancel')
    expect(startCalls(calls)).toEqual([])

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect(startCalls(calls)[0].body).toMatchObject({ confirmCapacityWarning: true })
    expect(view(wrapper).find('[data-testid="sprint-started-name"]').text()).toContain('Sprint 2 - Équipe Alpha')
  })

  it('shows a refused start in the prompt or the panel and starts nothing', async () => {
    const { calls } = setup({ startFailure: { status: 409, error: 'The team already has an active sprint.' } })
    const wrapper = await validating(202)

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect(view(wrapper).text()).toContain('The team already has an active sprint.')
    expect(view(wrapper).find('[data-testid="sprint-started-name"]').exists()).toBe(false)
  })
})
