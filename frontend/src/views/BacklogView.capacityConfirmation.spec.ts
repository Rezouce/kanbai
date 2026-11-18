import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend, type FakeSprintStartBackend } from '../testing/fakeSprintStartBackend'
import type { RecordedCall } from '../testing/fakeAccountBackend'

/**
 * TASK 192: the capacity confirmation is about the deviation shown to the user, and only the user
 * gives it.
 *
 * Contract:
 * - Preparation (SprintPreparation): the box `sprint-capacity-confirm` is unchecked again as soon
 *   as the planned total (hence the deviation answered by sprint-preparation) changes; continuing
 *   then needs a new confirmation.
 * - Validation (SprintStartValidation): when POST sprint-start-validation reports a capacity
 *   warning that the user did not confirm in the preparation for this planned total (no warning
 *   at the preparation, or a different total), the step shows `sprint-start-capacity-warning`
 *   (with the deviation in percent) and an unchecked box `sprint-start-capacity-confirm`;
 *   `sprint-start` stays disabled until it is checked. POST /api/teams/{id}/sprints carries
 *   confirmCapacityWarning: true only after this explicit check (or the preparation one for the
 *   same total, see BacklogView.sprintStartConfirm.spec.ts).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

/** Alpha (top first): 201 R 6sp, 202 R 5sp, 204 R no sp (story points required). */
function setup(overrides: Partial<FakeSprintStartBackend> = {}): { backend: FakeSprintStartBackend; calls: RecordedCall[] } {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const backlogs = {
    [ALPHA.id]: [
      backlogTask(201, ALPHA, { title: 'Login page', backlogPosition: 0, readyForWork: true, storyPoints: 6 }),
      backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
      backlogTask(204, ALPHA, { title: 'Logout link', backlogPosition: 20, readyForWork: true, storyPoints: null }),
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

function byTestId(wrapper: VueWrapper, testId: string): DOMWrapper<Element> {
  return view(wrapper).find(`[data-testid="${testId}"]`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const element = byTestId(wrapper, testId)
  expect(element.exists(), testId).toBe(true)
  await element.trigger('click')
  await settle()
}

async function prepare(boundId: number): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  await click(wrapper, 'sprint-start-open')
  await view(wrapper).find('select[data-testid="sprint-team-select"]').setValue(String(ALPHA.id))
  await settle()
  await click(wrapper, `sprint-task-${boundId}`)
  await click(wrapper, 'sprint-selection-continue')
  expect(byTestId(wrapper, 'sprint-preparation-continue').exists()).toBe(true)
  return wrapper
}

async function plan(wrapper: VueWrapper, taskId: number, value: string): Promise<void> {
  await byTestId(wrapper, `planned-${taskId}`).setValue(value)
  await settle()
}

function checkbox(wrapper: VueWrapper, testId: string): HTMLInputElement {
  const element = byTestId(wrapper, testId)
  expect(element.exists(), testId).toBe(true)
  return element.element as HTMLInputElement
}

function startCalls(calls: RecordedCall[]): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/sprints`)
}

function confirmedStartCalls(calls: RecordedCall[]): RecordedCall[] {
  return startCalls(calls).filter((call) => (call.body as Record<string, unknown>).confirmCapacityWarning === true)
}

describe('BacklogView: the preparation confirmation follows the deviation (TASK 192)', () => {
  it('unchecks the capacity confirmation when the planned total changes', async () => {
    setup({ averageDoneStoryPoints: { [ALPHA.id]: 10 } })
    const wrapper = await prepare(202)

    // 6 + 5 = 11: exactly 10 %, no warning. 6 + 2.8 = 8.8: 12 %.
    expect(byTestId(wrapper, 'sprint-capacity-warning').exists()).toBe(false)
    await plan(wrapper, 202, '2.8')
    expect(byTestId(wrapper, 'sprint-capacity-warning').exists()).toBe(true)
    await byTestId(wrapper, 'sprint-capacity-confirm').setValue(true)
    await settle()
    expect(byTestId(wrapper, 'sprint-preparation-continue').attributes('disabled')).toBeUndefined()

    // 6 + 1 = 7: 30 %. The confirmation given for 12 % is not one for 30 %.
    await plan(wrapper, 202, '1')
    expect(byTestId(wrapper, 'sprint-capacity-warning').text()).toContain('(7)')
    expect(checkbox(wrapper, 'sprint-capacity-confirm').checked).toBe(false)
    expect(byTestId(wrapper, 'sprint-preparation-continue').attributes('disabled')).toBeDefined()

    await byTestId(wrapper, 'sprint-capacity-confirm').setValue(true)
    await settle()
    expect(byTestId(wrapper, 'sprint-preparation-continue').attributes('disabled')).toBeUndefined()
  })
})

describe('BacklogView: a capacity warning appearing at the validation (TASK 192)', () => {
  /**
   * Preparation: 6 + 5 + 4 (entered for 204, whose estimate is missing) = 15 against 15, no
   * warning. Validation: 204 is excluded (missing required story points, TASK 163), the kept total
   * is 11 against 15, about 27 %: a warning the user has never seen.
   */
  function setupLateWarning() {
    return setup({
      averageDoneStoryPoints: { [ALPHA.id]: 15 },
      storyPointsRequired: { 204: true },
      plannedViolationOverrides: { 204: null },
    })
  }

  it('requires an explicit confirmation before starting and sends none without it', async () => {
    const { calls } = setupLateWarning()
    const wrapper = await prepare(204)
    await plan(wrapper, 204, '4')
    expect(byTestId(wrapper, 'sprint-capacity-warning').exists()).toBe(false)

    await click(wrapper, 'sprint-preparation-continue')

    expect(byTestId(wrapper, 'sprint-excluded-tasks').exists()).toBe(true)
    const warning = byTestId(wrapper, 'sprint-start-capacity-warning')
    expect(warning.exists()).toBe(true)
    expect(warning.text()).toContain('27')
    expect(checkbox(wrapper, 'sprint-start-capacity-confirm').checked).toBe(false)
    expect(byTestId(wrapper, 'sprint-start').attributes('disabled')).toBeDefined()

    await byTestId(wrapper, 'sprint-start').trigger('click')
    await settle()
    expect(confirmedStartCalls(calls)).toEqual([])
    expect(byTestId(wrapper, 'sprint-started-name').exists()).toBe(false)

    await byTestId(wrapper, 'sprint-start-capacity-confirm').setValue(true)
    await settle()
    expect(byTestId(wrapper, 'sprint-start').attributes('disabled')).toBeUndefined()
    expect(startCalls(calls)).toEqual([])

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    expect(startCalls(calls)[0].body).toMatchObject({ confirmCapacityWarning: true })
    expect(byTestId(wrapper, 'sprint-started-name').text()).toContain('Équipe Alpha')
  })

  it('does not reuse a preparation confirmation given for another deviation', async () => {
    const { calls } = setupLateWarning()
    const wrapper = await prepare(204)

    // Preparation: 6 + 5 + 12 = 23 against 15, about 53 %, confirmed.
    await plan(wrapper, 204, '12')
    expect(byTestId(wrapper, 'sprint-capacity-warning').exists()).toBe(true)
    await byTestId(wrapper, 'sprint-capacity-confirm').setValue(true)
    await settle()
    await click(wrapper, 'sprint-preparation-continue')

    // Validation: 11 against 15 (204 excluded), another planned total: a new confirmation is needed.
    expect(byTestId(wrapper, 'sprint-start-capacity-warning').exists()).toBe(true)
    expect(checkbox(wrapper, 'sprint-start-capacity-confirm').checked).toBe(false)
    expect(byTestId(wrapper, 'sprint-start').attributes('disabled')).toBeDefined()
    expect(confirmedStartCalls(calls)).toEqual([])
  })
})
