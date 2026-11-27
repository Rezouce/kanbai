import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam, type RecordedCall } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend, type FakeSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { installSprintClosingBackend, type FakeActiveSprint, type FakeSprintClosingBackend } from '../testing/fakeSprintClosingBackend'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 175: the sprint screens of /backlog show the rule results of the server, never a copy of
 * the rules (App\Domain\Sprint\SprintSelectionBound, PlannedStoryPoints, SprintClosingRule). The
 * fakes stand for the server and their overrides answer values no frontend rule could compute.
 *
 * Contract of the view:
 * - Selection: a click on a task of the selection step (SprintTaskSelection's select event) POSTs
 *   /api/teams/{id}/sprint-selection {"boundTaskId"}; the selected rows are the items of the
 *   response. A refusal (4xx) selects nothing and shows, in `sprint-selection-bound-error`, the
 *   title of the clicked task and the message of the server. A response older than the last click
 *   is ignored; a reorder of the backlog clears the selection and the error.
 * - Preparation: SprintPreparation gets the items (plannedStoryPoints, violation) and the
 *   totalPlannedStoryPoints of the last POST sprint-preparation response; each change of a planned
 *   value POSTs sprint-preparation again (already the case for the capacity, TASK 138) and passes
 *   the new violations and total.
 * - Closing: each edit of the closing page (SprintClosingPreparation's change event, with the
 *   entries) POSTs /api/teams/{id}/active-sprint/closing-validation {"tasks": entries} and passes
 *   the items of the response (violations, storyPointsModified, revisedTotalStoryPoints) as the
 *   checks of the page; a response older than the last edit is ignored. The initial entries are
 *   checked the same way when the page opens. The final closing (`sprint-close-final`) is enabled
 *   only once the server answers canClose for the entries displayed (TASK 146).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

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
  return wrapper.find(SHOWN_VIEW)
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

function selectedRows(wrapper: VueWrapper): (string | undefined)[] {
  return view(wrapper)
    .findAll('[data-selected="true"]')
    .map((row) => row.attributes('data-testid'))
}

function posts(calls: RecordedCall[], suffix: string): RecordedCall[] {
  return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/${suffix}`)
}

describe('sprint start: selection and preparation of the server (TASK 175)', () => {
  /** Alpha (top first): 201 R 6sp, 202 R 5sp, 203 not ready 3sp, 204 R 2sp. */
  function setup(overrides: Partial<FakeSprintStartBackend> = {}) {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    const backlogs = {
      [ALPHA.id]: [
        backlogTask(201, ALPHA, { title: 'Login page', backlogPosition: 0, readyForWork: true, storyPoints: 6 }),
        backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
        backlogTask(203, ALPHA, { title: 'Not ready yet', backlogPosition: 20, readyForWork: false, storyPoints: 3 }),
        backlogTask(204, ALPHA, { title: 'Logout link', backlogPosition: 30, readyForWork: true, storyPoints: 2 }),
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

  async function openSelection(): Promise<VueWrapper> {
    const { wrapper } = await mountApp('/backlog')
    mounted.push(wrapper)
    await settle()
    await click(wrapper, 'sprint-start-open')
    await view(wrapper).find('select[data-testid="sprint-team-select"]').setValue(String(ALPHA.id))
    await settle()
    return wrapper
  }

  it('asks the server for the selection on a click and shows its answer', async () => {
    const { calls } = setup()
    const wrapper = await openSelection()

    await click(wrapper, 'sprint-task-202')

    expect(posts(calls, 'sprint-selection').map((call) => call.body)).toEqual([{ boundTaskId: 202 }])
    expect(selectedRows(wrapper)).toEqual(['sprint-task-201', 'sprint-task-202'])
    expect(byTestId(wrapper, 'sprint-selection-continue').attributes('disabled')).toBeUndefined()
  })

  it('shows a selection only the server could make', async () => {
    // 201 and 204 around a task not Ready for work.
    setup({ selectionOverrides: { 204: [201, 204] } })
    const wrapper = await openSelection()

    await click(wrapper, 'sprint-task-204')

    expect(selectedRows(wrapper)).toEqual(['sprint-task-201', 'sprint-task-204'])

    await click(wrapper, 'sprint-selection-continue')
    expect(byTestId(wrapper, 'sprint-prep-201').exists()).toBe(true)
    expect(byTestId(wrapper, 'sprint-prep-204').exists()).toBe(true)
    expect(byTestId(wrapper, 'sprint-prep-202').exists()).toBe(false)
  })

  it('shows the refusal of the server for a bound not Ready for work, with the task title', async () => {
    const { calls } = setup()
    const wrapper = await openSelection()
    await click(wrapper, 'sprint-task-202')

    await click(wrapper, 'sprint-task-203')

    expect(posts(calls, 'sprint-selection').map((call) => call.body)).toEqual([{ boundTaskId: 202 }, { boundTaskId: 203 }])
    const error = byTestId(wrapper, 'sprint-selection-bound-error')
    expect(error.exists()).toBe(true)
    expect(error.text()).toContain('Not ready yet')
    expect(error.text()).toContain('Task 203 is not Ready for work: it cannot bound the sprint selection.')
    expect(selectedRows(wrapper)).toEqual([])
    expect(byTestId(wrapper, 'sprint-selection-continue').attributes('disabled')).toBeDefined()

    // A valid click afterwards clears the error.
    await click(wrapper, 'sprint-task-201')
    expect(byTestId(wrapper, 'sprint-selection-bound-error').exists()).toBe(false)
    expect(selectedRows(wrapper)).toEqual(['sprint-task-201'])
  })

  it('clears the selection when the backlog is reordered', async () => {
    setup()
    const wrapper = await openSelection()
    await click(wrapper, 'sprint-task-202')

    await click(wrapper, 'move-down-201')

    expect(selectedRows(wrapper)).toEqual([])
    expect(byTestId(wrapper, 'sprint-selection-continue').attributes('disabled')).toBeDefined()
  })

  it('shows the violations and the total of the server in the preparation', async () => {
    // 6 and 5 planned (the estimates): no local rule would refuse them.
    const { backend } = setup({ plannedViolationOverrides: { 202: 'exceeds_estimate' }, plannedTotalOverrides: { [ALPHA.id]: 99 } })
    const wrapper = await openSelection()
    await click(wrapper, 'sprint-task-202')
    await click(wrapper, 'sprint-selection-continue')

    expect(byTestId(wrapper, 'planned-error-202').attributes('data-violation')).toBe('exceeds_estimate')
    expect(byTestId(wrapper, 'planned-error-201').exists()).toBe(false)
    expect(byTestId(wrapper, 'sprint-planned-total').text()).toContain('99')
    expect(byTestId(wrapper, 'sprint-preparation-continue').attributes('disabled')).toBeDefined()

    // The server accepts the next values: the view passes its new answer.
    backend.plannedViolationOverrides = {}
    backend.plannedTotalOverrides = {}
    await byTestId(wrapper, 'planned-202').setValue('4')
    await settle()

    expect(byTestId(wrapper, 'planned-error-202').exists()).toBe(false)
    expect(byTestId(wrapper, 'sprint-planned-total').text()).toContain('10')
    expect(byTestId(wrapper, 'sprint-preparation-continue').attributes('disabled')).toBeUndefined()
  })

  it('shows a violation of the server after a change of a planned value', async () => {
    const { calls } = setup()
    const wrapper = await openSelection()
    await click(wrapper, 'sprint-task-202')
    await click(wrapper, 'sprint-selection-continue')
    const before = posts(calls, 'sprint-preparation').length

    await byTestId(wrapper, 'planned-201').setValue('7')
    await settle()

    expect(posts(calls, 'sprint-preparation')).toHaveLength(before + 1)
    expect(byTestId(wrapper, 'planned-error-201').attributes('data-violation')).toBe('exceeds_estimate')
    expect(byTestId(wrapper, 'sprint-planned-total').text()).toContain('12')
    expect(byTestId(wrapper, 'sprint-preparation-continue').attributes('disabled')).toBeDefined()
  })
})

describe('sprint closing: checks of the server (TASK 175)', () => {
  /** 501 in progress, 5 planned, initial total 5; 502 Done, 3 planned, initial total 3. */
  function activeSprint(): FakeActiveSprint {
    return {
      id: 40,
      number: 6,
      name: 'Sprint 6 - Équipe Alpha',
      startedAt: '2026-10-27T08:00:00.000+00:00',
      items: [
        {
          task: backlogTask(501, ALPHA, { title: 'Login page', status: 'in_progress', storyPoints: 5, inActiveSprint: true, readyForWork: true }),
          plannedStoryPoints: 5,
          initialTotalStoryPoints: 5,
          addedAfterStart: false,
        },
        {
          task: backlogTask(502, ALPHA, { title: 'Signup page', status: 'done', storyPoints: 3, inActiveSprint: true, readyForWork: true }),
          plannedStoryPoints: 3,
          initialTotalStoryPoints: 3,
          addedAfterStart: false,
        },
      ],
    }
  }

  function setup(overrides: Partial<FakeSprintClosingBackend> = {}) {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    const sprint = activeSprint()
    const backlogs = { [ALPHA.id]: sprint.items.map((item, index) => ({ ...item.task, backlogPosition: index * 10 })) }
    installBacklogBackend({ teams: [ALPHA], backlogs })
    installSprintStartBackend({
      teams: [ALPHA],
      teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: true }],
      backlogs,
    })
    return installSprintClosingBackend({ teams: [ALPHA], activeSprints: { [ALPHA.id]: sprint }, ...overrides })
  }

  async function openClosing(): Promise<VueWrapper> {
    const { wrapper } = await mountApp('/backlog')
    mounted.push(wrapper)
    await settle()
    await click(wrapper, 'sprint-close-open')
    return wrapper
  }

  async function enter(wrapper: VueWrapper, taskId: number, done: string, remaining: string): Promise<void> {
    await byTestId(wrapper, `closing-done-${taskId}`).setValue(done)
    await byTestId(wrapper, `closing-remaining-${taskId}`).setValue(remaining)
    await settle()
  }

  function violations(wrapper: VueWrapper, taskId: number): (string | undefined)[] {
    return view(wrapper)
      .findAll(`[data-testid="closing-violation-${taskId}"]`)
      .map((violation) => violation.attributes('data-violation'))
  }

  it('has the server check each edit and shows its violations and revised totals', async () => {
    const { calls } = setup()
    const wrapper = await openClosing()

    await enter(wrapper, 501, '2', '0')

    const checks = posts(calls, 'active-sprint/closing-validation')
    expect(checks.length).toBeGreaterThan(0)
    expect(checks.at(-1)!.body).toEqual({
      tasks: [
        { taskId: 501, doneStoryPoints: 2, remainingStoryPoints: 0, comment: null },
        { taskId: 502, doneStoryPoints: null, remainingStoryPoints: null, comment: null },
      ],
    })
    // 2 + 0 instead of the initial 5: a modification too, so a comment is required.
    expect(violations(wrapper, 501)).toEqual(['remaining_story_points_not_positive', 'comment_required'])
    expect(byTestId(wrapper, 'closing-comment-501').exists()).toBe(true)
    expect(violations(wrapper, 502)).toEqual(['done_story_points_required'])
    expect(byTestId(wrapper, 'closing-revised-501').text()).toBe('2')
    // Refused entries: the final closing stays disabled, and a check of the server closes nothing.
    expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled')).toBeDefined()
    expect(posts(calls, 'active-sprint/closing')).toEqual([])
  })

  it('shows the violations, revised total and comment request of the server, where no local rule would', async () => {
    // The server accepts 501 whatever is entered and, for 502 (3 done + 0 remaining, its planned
    // split: no modification for the rule), asks a comment and gives its own revised total.
    setup({
      validationOverrides: {
        501: { violations: [] },
        502: { storyPointsModified: true, violations: ['comment_required'], revisedTotalStoryPoints: 42 },
      },
    })
    const wrapper = await openClosing()

    await enter(wrapper, 502, '3', '0')

    expect(violations(wrapper, 501)).toEqual([])
    expect(violations(wrapper, 502)).toEqual(['comment_required'])
    expect(byTestId(wrapper, 'closing-revised-502').text()).toBe('42')
    expect(byTestId(wrapper, 'closing-comment-502').exists()).toBe(true)
    expect(byTestId(wrapper, 'closing-comment-501').exists()).toBe(false)
  })

  it('offers the final closing once the entries are accepted by the server', async () => {
    const { calls } = setup()
    const wrapper = await openClosing()

    await enter(wrapper, 501, '5', '1')
    expect(byTestId(wrapper, 'closing-comment-501').exists()).toBe(true)
    await byTestId(wrapper, 'closing-comment-501').setValue('One more point')
    await settle()
    expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled')).toBeDefined()
    await enter(wrapper, 502, '3', '0')
    expect(violations(wrapper, 501)).toEqual([])
    expect(violations(wrapper, 502)).toEqual([])

    expect(posts(calls, 'active-sprint/closing-validation').at(-1)!.body).toEqual({
      tasks: [
        { taskId: 501, doneStoryPoints: 5, remainingStoryPoints: 1, comment: 'One more point' },
        { taskId: 502, doneStoryPoints: 3, remainingStoryPoints: 0, comment: null },
      ],
    })
    expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled')).toBeUndefined()
    expect(byTestId(wrapper, 'sprint-closing-ready').exists()).toBe(true)
  })
})
