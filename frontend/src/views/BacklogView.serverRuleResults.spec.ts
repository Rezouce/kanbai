import { afterEach, describe, expect, it, vi } from 'vitest'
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
 * TASK 138: the sprint start screens of /backlog show the rule results of the server, with the
 * same display as before (see BacklogView.sprintStartConfirm.spec.ts and
 * BacklogView.sprintStartConsequences.spec.ts, unchanged). Fake API:
 * src/testing/fakeSprintStartBackend.ts, whose `capacityOverrides` answer values that no frontend
 * rule could have computed.
 *
 * Contract of the view:
 * - Preparation: the view passes to SprintPreparation the "capacity" of the last
 *   POST /api/teams/{id}/sprint-preparation response. On each change of a planned value
 *   (SprintPreparation's change event), it POSTs sprint-preparation again (same boundTaskId,
 *   "planned" = all the current values, no timer: the request is sent right away) and passes the
 *   new capacity; a response older than the last request is ignored.
 * - Validation: the view passes to SprintStartValidation each item's "violation", the
 *   "missingStoryPoints.taskIds" (as missingStoryPointsWarning) and the "capacity" of the
 *   POST /api/teams/{id}/sprint-start-validation response.
 * - Start: confirmCapacityWarning: true is sent when the validation's capacity.warning is true
 *   (the preparation step could only be passed by confirming it).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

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

function view(wrapper: VueWrapper): DOMWrapper<Element> {
  return wrapper.find('[data-testid="view-backlog"]')
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const element = view(wrapper).find(`[data-testid="${testId}"]`)
  expect(element.exists(), testId).toBe(true)
  await element.trigger('click')
  await settle()
}

/** Opens the backlog, chooses Alpha and goes to the preparation with the tasks up to boundId. */
async function prepare(boundId: number): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  await click(wrapper, 'sprint-start-open')
  await view(wrapper).find('select[data-testid="sprint-team-select"]').setValue(String(ALPHA.id))
  await settle()
  await click(wrapper, `sprint-task-${boundId}`)
  await click(wrapper, 'sprint-selection-continue')
  expect(view(wrapper).find('[data-testid="sprint-preparation-continue"]').exists()).toBe(true)
  return wrapper
}

const normalized = (text: string): string => text.replace(/\s+/g, ' ').trim()

function capacityWarning(wrapper: VueWrapper): DOMWrapper<Element> {
  return view(wrapper).find('[data-testid="sprint-capacity-warning"]')
}

function preparationContinue(wrapper: VueWrapper): DOMWrapper<Element> {
  return view(wrapper).find('[data-testid="sprint-preparation-continue"]')
}

function preparationCalls(calls: RecordedCall[]): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/sprint-preparation`)
}

function startCalls(calls: RecordedCall[]): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/sprints`)
}

function consequences(wrapper: VueWrapper): string[] {
  return view(wrapper)
    .findAll('[data-testid="confirm-dialog-consequence"]')
    .map((line) => line.text())
}

describe('BacklogView: capacity of the server in the preparation (TASK 138)', () => {
  it('shows the warning of the server with its threshold, where no local rule would warn', async () => {
    // 6 + 5 = 11 against an average of 11: no deviation, but the server warns (threshold 2 %).
    setup({
      averageDoneStoryPoints: { [ALPHA.id]: 11 },
      capacityOverrides: { [ALPHA.id]: { warning: true, deviationPercent: 3, thresholdPercent: 2 } },
    })
    const wrapper = await prepare(202)

    expect(capacityWarning(wrapper).exists()).toBe(true)
    expect(normalized(capacityWarning(wrapper).get('p').text())).toBe(
      "Le total prévu (11) s'écarte de plus de 2 % de la capacité moyenne des derniers sprints (11).",
    )
    expect(preparationContinue(wrapper).attributes('disabled')).toBeDefined()

    await view(wrapper).find('[data-testid="sprint-capacity-confirm"]').setValue(true)
    await settle()
    expect(preparationContinue(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('shows no warning when the server sends none, and starts without capacity confirmation', async () => {
    // 11 against an average of 1: a huge deviation, but the server says no warning.
    const { calls } = setup({
      averageDoneStoryPoints: { [ALPHA.id]: 1 },
      capacityOverrides: { [ALPHA.id]: { warning: false } },
    })
    const wrapper = await prepare(202)

    expect(capacityWarning(wrapper).exists()).toBe(false)
    expect(preparationContinue(wrapper).attributes('disabled')).toBeUndefined()

    await click(wrapper, 'sprint-preparation-continue')
    await click(wrapper, 'sprint-start')
    expect(consequences(wrapper).join('\n')).not.toContain(consequencesOf('capacity-warning', {})[1])
    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect((startCalls(calls)[0].body as Record<string, unknown>).confirmCapacityWarning).not.toBe(true)
  })

  it('asks the server again on each planned value change and shows its new answer', async () => {
    const { calls } = setup({ averageDoneStoryPoints: { [ALPHA.id]: 10 } })
    const wrapper = await prepare(202)
    const before = preparationCalls(calls).length
    // 6 + 5 = 11 against 10: exactly 10 %.
    expect(capacityWarning(wrapper).exists()).toBe(false)

    // 6 + 2 = 8 against 10: 20 %.
    await view(wrapper).find('[data-testid="planned-202"]').setValue('2')
    await settle()

    expect(preparationCalls(calls)).toHaveLength(before + 1)
    expect(preparationCalls(calls)[before].body).toMatchObject({
      boundTaskId: 202,
      planned: [
        { taskId: 201, storyPoints: 6 },
        { taskId: 202, storyPoints: 2 },
      ],
    })
    expect(capacityWarning(wrapper).exists()).toBe(true)
    expect(preparationContinue(wrapper).attributes('disabled')).toBeDefined()

    // Back to 6 + 5 = 11: the server answers no warning again.
    await view(wrapper).find('[data-testid="planned-202"]').setValue('5')
    await settle()

    expect(preparationCalls(calls)).toHaveLength(before + 2)
    expect(capacityWarning(wrapper).exists()).toBe(false)
    expect(preparationContinue(wrapper).attributes('disabled')).toBeUndefined()
  })
})

describe('BacklogView: results of the server in the validations (TASK 138)', () => {
  it('shows a violation found by the server at the validation', async () => {
    const { backend } = setup()
    const wrapper = await prepare(202)

    // Task 202 is no longer Ready for work when the server checks again.
    backend.backlogs[ALPHA.id].find((task) => task.id === 202)!.readyForWork = false
    await click(wrapper, 'sprint-preparation-continue')

    const violation = view(wrapper).find('[data-testid="start-violation-202"]')
    expect(violation.exists()).toBe(true)
    expect(violation.attributes('data-violation')).toBe('not_ready_for_work')
    expect(view(wrapper).find('[data-testid="start-violation-201"]').exists()).toBe(false)
    expect(view(wrapper).find('[data-testid="sprint-start"]').attributes('disabled')).toBeDefined()
  })

  it('lists the tasks the server flags without story points', async () => {
    setup()
    const wrapper = await prepare(204)

    await click(wrapper, 'sprint-preparation-continue')

    const warning = view(wrapper).find('[data-testid="sprint-missing-sp-warning"]')
    expect(warning.exists()).toBe(true)
    expect(warning.findAll('li').map((li) => li.text())).toEqual(['Logout link'])
  })

  it('announces the deviation of the server at the start and sends the capacity confirmation', async () => {
    // 11 against 20 would be 45 %: the server says 37.
    const { calls } = setup({
      averageDoneStoryPoints: { [ALPHA.id]: 20 },
      capacityOverrides: { [ALPHA.id]: { deviationPercent: 37 } },
    })
    const wrapper = await prepare(202)
    expect(capacityWarning(wrapper).exists()).toBe(true)
    await view(wrapper).find('[data-testid="sprint-capacity-confirm"]').setValue(true)
    await settle()
    await click(wrapper, 'sprint-preparation-continue')

    await click(wrapper, 'sprint-start')

    expect(consequences(wrapper).slice(-2)).toEqual(
      consequencesOf('capacity-warning', { deviationPercent: 37, plannedStoryPoints: 11, averageDoneStoryPoints: 20 }),
    )

    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect(startCalls(calls)[0].body).toMatchObject({ confirmCapacityWarning: true })
  })
})
