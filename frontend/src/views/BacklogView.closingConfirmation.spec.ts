import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { installSprintClosingBackend, type FakeActiveSprint } from '../testing/fakeSprintClosingBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 107: the definitive sprint closing (second « Terminer sprint », `sprint-close-final`, a
 * ConfirmedAction, see BacklogView.sprintClosing.spec.ts) announces its consequences with the
 * shared texts of components/confirm/sensitiveOperations.ts:
 * - the dialog lists exactly consequencesOf('close-sprint', {sprintName, doneTaskCount,
 *   remainingTaskCount}): sprintName is the name of the active sprint, doneTaskCount the number of
 *   tasks of the sprint whose status is Done, remainingTaskCount the number of the others;
 * - cancelling sends no closing and leaves the sprint active (no data changed);
 * - confirming sends POST /api/teams/{id}/active-sprint/closing with "confirmed": true.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const SPRINT_NAME = 'Sprint 6 - Équipe Alpha'

/** 201 in progress, 202 Done, 204 To do (added after the start): 1 Done, 2 not finished. */
function activeSprint(): FakeActiveSprint {
  return {
    id: 40,
    number: 6,
    name: SPRINT_NAME,
    startedAt: '2026-10-27T08:00:00.000+00:00',
    items: [
      {
        task: backlogTask(201, ALPHA, { title: 'Login page', status: 'in_progress', storyPoints: 5, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 3,
        initialTotalStoryPoints: 5,
        addedAfterStart: false,
      },
      {
        task: backlogTask(202, ALPHA, { title: 'Signup page', status: 'done', storyPoints: 2, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 2,
        initialTotalStoryPoints: 2,
        addedAfterStart: false,
      },
      {
        task: backlogTask(204, ALPHA, { title: 'Logout link', status: 'todo', storyPoints: 1, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: null,
        initialTotalStoryPoints: 1,
        addedAfterStart: true,
      },
    ],
  }
}

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const sprint = activeSprint()
  const backlogs = { [ALPHA.id]: sprint.items.map((item, index) => ({ ...item.task, backlogPosition: index * 10 })) }
  installBacklogBackend({ teams: [ALPHA], backlogs })
  installSprintStartBackend({
    teams: [ALPHA],
    teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: true }],
    backlogs,
  })
  return installSprintClosingBackend({ teams: [ALPHA], activeSprints: { [ALPHA.id]: sprint }, closedSprints: {} })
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

function byTestId(wrapper: VueWrapper, testId: string): DOMWrapper<Element> {
  return wrapper.find(SHOWN_VIEW).find(`[data-testid="${testId}"]`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const button = byTestId(wrapper, testId)
  expect(button.exists(), `${testId} should be shown`).toBe(true)
  await button.trigger('click')
  await settle()
}

async function enter(wrapper: VueWrapper, taskId: number, done: string, remaining: string): Promise<void> {
  await byTestId(wrapper, `closing-done-${taskId}`).setValue(done)
  await byTestId(wrapper, `closing-remaining-${taskId}`).setValue(remaining)
  await settle()
}

/** Opens the closing and enters valid values, which the server accepts (final closing enabled). */
async function validated(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  await click(wrapper, 'sprint-close-open')
  await enter(wrapper, 201, '3', '2')
  await enter(wrapper, 202, '2', '0')
  await enter(wrapper, 204, '0', '1')
  expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled'), 'the server should accept the entries').toBeUndefined()
  return wrapper
}

function closings(calls: { method: string; url: string; body?: unknown }[]) {
  return calls.filter((call) => call.method === 'POST' && call.url.endsWith(`/api/teams/${ALPHA.id}/active-sprint/closing`))
}

describe('BacklogView: confirmation of the definitive sprint closing (TASK 107)', () => {
  it('lists the consequences of the shared close-sprint texts', async () => {
    const { calls } = setup()
    const wrapper = await validated()

    await click(wrapper, 'sprint-close-final')

    const consequences = byTestId(wrapper, 'confirm-dialog')
      .findAll('[data-testid="confirm-dialog-consequence"]')
      .map((item) => item.text())
    expect(consequences).toEqual(consequencesOf('close-sprint', { sprintName: SPRINT_NAME, doneTaskCount: 1, remainingTaskCount: 2 }))
    expect(closings(calls)).toEqual([])
  })

  it('changes nothing when cancelled', async () => {
    const { calls, backend } = setup()
    const wrapper = await validated()
    await click(wrapper, 'sprint-close-final')

    await click(wrapper, 'confirm-dialog-cancel')

    expect(closings(calls)).toEqual([])
    expect(backend.activeSprints[ALPHA.id]).not.toBeNull()
    expect(byTestId(wrapper, 'confirm-dialog').exists()).toBe(false)
    expect(byTestId(wrapper, 'sprint-closed').exists()).toBe(false)
  })

  it('sends the confirmation flag once confirmed', async () => {
    const { calls } = setup()
    const wrapper = await validated()
    await click(wrapper, 'sprint-close-final')

    await click(wrapper, 'confirm-dialog-confirm')

    expect(closings(calls)).toHaveLength(1)
    expect(closings(calls)[0].body).toMatchObject({ confirmed: true })
  })
})
