import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import type { Router } from 'vue-router'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { capacitySprint, installSprintClosingBackend, type FakeActiveSprint, type FakeCapacitySprint } from '../testing/fakeSprintClosingBackend'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 101: capacity history in the sprint start screen (TASK 047) and the sprint closing from
 * the backlog screen (TASK 052, 053, 054). Fake API: src/testing/fakeSprintClosingBackend.ts
 * (capacity history, GET/POST active-sprint/closing, closing-validation, see its contract) on top
 * of fakeSprintStartBackend, fakeBacklogBackend and fakeAccountBackend.
 *
 * DOM contract (inside data-testid="view-backlog", and data-testid="view-sprint-closing" for the
 * closing page, a route of its own: /teams/{id}/sprint-closing, SprintClosingView.vue):
 * - capacity history: once a team is chosen in the sprint start (`sprint-team-select`), its history
 *   (GET /api/teams/{id}/sprint-capacity-history) is shown with SprintCapacityHistory.vue
 *   (`sprint-capacity-history`, rows `capacity-sprint-{id}`, `capacity-done-{id}`,
 *   `capacity-not-planned-{id}`): four sprints at most, nothing without closed sprint;
 * - a button `sprint-close-open` ("Terminer sprint") is shown when the team selected in the header
 *   has an active sprint, and only then; `sprint-start-open` ("Démarrer un sprint") only when it
 *   has none.
 *   A click on `sprint-close-open` opens the closing page, which loads GET
 *   /api/teams/{id}/active-sprint/closing and shows SprintClosingPreparation.vue (rows
 *   `closing-item-{id}`, `closing-status-{id}`,
 *   `closing-planned-{id}`, `closing-initial-{id}`, inputs `closing-done-{id}`,
 *   `closing-remaining-{id}`, `closing-comment-{id}`, `closing-violation-{id}` with
 *   data-violation, `sprint-closing-back`): title, assignee names, current status, planned story
 *   points and initial total of each task of the sprint only;
 * - the server checks the entries (POST .../closing-validation) as they are entered (the initial
 *   ones included); a second « Terminer sprint » button `sprint-close-final` is shown, disabled
 *   until the server answers canClose for the entries displayed (never enabled before). It is a
 *   ConfirmedAction (triggerTestId `sprint-close-final`): the
 *   dialog `confirm-dialog` lists consequences (`confirm-dialog-consequence`) saying the sprint
 *   cannot be reopened; `confirm-dialog-cancel` calls nothing; `confirm-dialog-confirm` calls POST
 *   /api/teams/{id}/active-sprint/closing with the same entries;
 * - once closed, the backlog is shown again: `sprint-closed` shows the name of the closed sprint and
 *   `sprint-close-open` is no longer offered (the team has no active sprint); nothing reopens it.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }
const GAMMA: FakeTeam = { id: 3, name: 'Équipe Gamma', archived: false }

const ALICE = { id: 11, name: 'Alice', avatar: null }
const BOB = { id: 12, name: 'Bob', avatar: null }

/**
 * Alpha has an active sprint: 201 in progress (planned 3, initial total 5, Alice), 202 Done
 * (planned 2, initial total 2, Bob), 204 added after the start (planned -, initial total 1,
 * Alice and Bob). 203 is in the backlog of Alpha but not in the sprint.
 */
function activeSprint(): FakeActiveSprint {
  return {
    id: 40,
    number: 6,
    name: 'Sprint 6 - Équipe Alpha',
    startedAt: '2026-10-27T08:00:00.000+00:00',
    items: [
      {
        task: backlogTask(201, ALPHA, { title: 'Login page', status: 'in_progress', storyPoints: 5, assignees: [ALICE], inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 3,
        initialTotalStoryPoints: 5,
        addedAfterStart: false,
      },
      {
        task: backlogTask(202, ALPHA, { title: 'Signup page', status: 'done', storyPoints: 2, assignees: [BOB], inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 2,
        initialTotalStoryPoints: 2,
        addedAfterStart: false,
      },
      {
        task: backlogTask(204, ALPHA, { title: 'Logout link', status: 'todo', storyPoints: 1, assignees: [ALICE, BOB], inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: null,
        initialTotalStoryPoints: 1,
        addedAfterStart: true,
      },
    ],
  }
}

function setup(options: { selectedTeamId?: number; alphaActive?: boolean; closed?: Record<number, FakeCapacitySprint[]> } = {}) {
  const alphaActive = options.alphaActive ?? true
  installAccountBackend({ selectedTeamId: options.selectedTeamId ?? ALPHA.id, teams: [ALPHA, BETA, GAMMA] })
  const sprint = activeSprint()
  const backlogs = {
    [ALPHA.id]: [
      ...(alphaActive ? sprint.items.map((item, index) => ({ ...item.task, backlogPosition: index * 10 })) : []),
      backlogTask(203, ALPHA, { title: 'Not in the sprint', backlogPosition: 100, readyForWork: true, storyPoints: 3 }),
    ],
    [BETA.id]: [backlogTask(301, BETA, { title: 'Beta ready', backlogPosition: 0, readyForWork: true, storyPoints: 1 })],
    [GAMMA.id]: [backlogTask(401, GAMMA, { title: 'Gamma ready', backlogPosition: 0, readyForWork: true, storyPoints: 2 })],
  }
  installBacklogBackend({ teams: [ALPHA, BETA, GAMMA], backlogs })
  const start = installSprintStartBackend({
    teams: [ALPHA, BETA, GAMMA],
    teamOptions: [
      { id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: alphaActive },
      { id: BETA.id, name: BETA.name, member: true, hasActiveSprint: false },
      { id: GAMMA.id, name: GAMMA.name, member: true, hasActiveSprint: false },
    ],
    backlogs,
  })
  return installSprintClosingBackend({
    teamOptions: start.backend.teamOptions,
    teams: [ALPHA, BETA, GAMMA],
    activeSprints: { [ALPHA.id]: alphaActive ? sprint : null },
    closedSprints: options.closed ?? {},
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
  return wrapper.find(SHOWN_VIEW)
}

function byTestId(wrapper: VueWrapper, testId: string): DOMWrapper<Element> {
  return view(wrapper).find(`[data-testid="${testId}"]`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const button = byTestId(wrapper, testId)
  expect(button.exists(), `${testId} should be shown`).toBe(true)
  await button.trigger('click')
  await settle()
}

async function chooseSprintTeam(wrapper: VueWrapper, teamId: number): Promise<void> {
  await view(wrapper).find('select[data-testid="sprint-team-select"]').setValue(String(teamId))
  await settle()
}

function closingIds(wrapper: VueWrapper): number[] {
  return view(wrapper)
    .findAll('[data-testid^="closing-item-"]')
    .map((row) => Number(row.attributes('data-testid')!.replace('closing-item-', '')))
}

function violations(wrapper: VueWrapper, taskId: number): string[] {
  return view(wrapper)
    .findAll(`[data-testid="closing-violation-${taskId}"]`)
    .map((violation) => violation.attributes('data-violation')!)
}

async function enter(wrapper: VueWrapper, taskId: number, done: string, remaining: string): Promise<void> {
  await byTestId(wrapper, `closing-done-${taskId}`).setValue(done)
  await byTestId(wrapper, `closing-remaining-${taskId}`).setValue(remaining)
  await settle()
}

/** Whether the final « Terminer sprint » (always shown on the closing page) is enabled. */
function finalEnabled(wrapper: VueWrapper): boolean {
  const button = byTestId(wrapper, 'sprint-close-final')
  expect(button.exists(), 'sprint-close-final should be shown').toBe(true)
  return button.attributes('disabled') === undefined
}

async function openClosing(wrapper: VueWrapper): Promise<void> {
  await click(wrapper, 'sprint-close-open')
}

/** Valid entries without any story points modification. */
async function enterValidEntries(wrapper: VueWrapper): Promise<void> {
  await enter(wrapper, 201, '3', '2')
  await enter(wrapper, 202, '2', '0')
  await enter(wrapper, 204, '0', '1')
}

function closingCalls(calls: { method: string; url: string; body?: unknown }[], method: string, suffix: string) {
  return calls.filter((call) => call.method === method && call.url.endsWith(suffix))
}

describe('BacklogView: capacity history in the sprint start (TASK 101, TASK 047)', () => {
  const history = [15, 14, 13, 12, 11].map((id) => capacitySprint(id, id * 2, id - 10, { name: `Sprint ${id} - Équipe Beta` }))

  it('shows the four last closed sprints of the chosen team with the Not planned volume apart', async () => {
    // Header team Beta (no active sprint): « Démarrer un sprint » is offered.
    const { calls } = setup({ selectedTeamId: BETA.id, closed: { [BETA.id]: history } })
    const wrapper = await openBacklog()
    await click(wrapper, 'sprint-start-open')

    await chooseSprintTeam(wrapper, BETA.id)

    expect(calls.some((call) => call.method === 'GET' && call.url === `/api/teams/${BETA.id}/sprint-capacity-history`)).toBe(true)
    const section = byTestId(wrapper, 'sprint-capacity-history')
    expect(section.exists()).toBe(true)
    const rows = section.findAll('[data-testid^="capacity-sprint-"]')
    expect(rows.map((row) => row.attributes('data-testid'))).toEqual([
      'capacity-sprint-15',
      'capacity-sprint-14',
      'capacity-sprint-13',
      'capacity-sprint-12',
    ])
    expect(section.text()).toContain('Sprint 15 - Équipe Beta')
    expect(section.text()).not.toContain('Sprint 11 - Équipe Beta')
    expect(byTestId(wrapper, 'capacity-done-15').text()).toContain('30')
    expect(byTestId(wrapper, 'capacity-not-planned-15').text()).toContain('5')
    expect(byTestId(wrapper, 'capacity-done-12').text()).toContain('24')
    expect(byTestId(wrapper, 'capacity-not-planned-12').text()).toContain('2')
  })

  it('shows nothing when the chosen team has no closed sprint', async () => {
    // Header team Beta (no active sprint): « Démarrer un sprint » is offered.
    setup({ selectedTeamId: BETA.id, closed: { [BETA.id]: history } })
    const wrapper = await openBacklog()
    await click(wrapper, 'sprint-start-open')

    await chooseSprintTeam(wrapper, GAMMA.id)

    expect(byTestId(wrapper, 'sprint-capacity-history').exists()).toBe(false)
  })

  it('follows the team chosen: the history of the previous team is not kept', async () => {
    // Header team Beta (no active sprint): « Démarrer un sprint » is offered.
    setup({ selectedTeamId: BETA.id, closed: { [BETA.id]: history } })
    const wrapper = await openBacklog()
    await click(wrapper, 'sprint-start-open')
    await chooseSprintTeam(wrapper, BETA.id)
    expect(byTestId(wrapper, 'sprint-capacity-history').exists()).toBe(true)

    await chooseSprintTeam(wrapper, GAMMA.id)

    expect(byTestId(wrapper, 'sprint-capacity-history').exists()).toBe(false)
  })
})

describe('BacklogView: closing the sprint (TASK 101, TASK 052 to 054)', () => {
  describe('first click on « Terminer sprint »: the closing page', () => {
    it('offers « Terminer sprint » when the team of the header has an active sprint', async () => {
      setup()
      const wrapper = await openBacklog()

      const button = byTestId(wrapper, 'sprint-close-open')
      expect(button.exists()).toBe(true)
      expect(button.text()).toContain('Terminer sprint')
      // A team runs one sprint at a time: no new start while this one is active.
      expect(byTestId(wrapper, 'sprint-start-open').exists()).toBe(false)
      expect(view(wrapper).find('[data-testid^="closing-item-"]').exists()).toBe(false)
    })

    it('does not offer it when the team of the header has no active sprint', async () => {
      setup({ selectedTeamId: BETA.id })
      const wrapper = await openBacklog()

      expect(byTestId(wrapper, 'sprint-close-open').exists()).toBe(false)
      expect(byTestId(wrapper, 'sprint-start-open').exists()).toBe(true)
    })

    it('lists only the tasks of the sprint with title, assignees, status, planned story points and initial total', async () => {
      const { calls } = setup()
      const wrapper = await openBacklog()

      await openClosing(wrapper)

      expect(closingCalls(calls, 'GET', `/api/teams/${ALPHA.id}/active-sprint/closing`)).toHaveLength(1)
      expect(closingIds(wrapper)).toEqual([201, 202, 204])
      expect(view(wrapper).find('[data-testid="closing-item-203"]').exists()).toBe(false)

      const first = byTestId(wrapper, 'closing-item-201')
      expect(first.text()).toContain('Login page')
      expect(first.text()).toContain('Alice')
      expect(byTestId(wrapper, 'closing-status-201').text()).toContain('In progress')
      expect(byTestId(wrapper, 'closing-planned-201').text()).toBe('3')
      expect(byTestId(wrapper, 'closing-initial-201').text()).toBe('5')

      expect(byTestId(wrapper, 'closing-item-202').text()).toContain('Bob')
      expect(byTestId(wrapper, 'closing-status-202').text()).toContain('Done')
      expect(byTestId(wrapper, 'closing-initial-202').text()).toBe('2')

      const added = byTestId(wrapper, 'closing-item-204')
      expect(added.text()).toContain('Logout link')
      expect(added.text()).toContain('Alice')
      expect(added.text()).toContain('Bob')
      expect(byTestId(wrapper, 'closing-planned-204').text()).toBe('-')
      expect(byTestId(wrapper, 'closing-initial-204').text()).toBe('1')

      // The first click never closes the sprint: the initial entries are only checked.
      expect(calls.filter((call) => call.method === 'POST').map((call) => call.url)).toEqual([`/api/teams/${ALPHA.id}/active-sprint/closing-validation`])
      expect(finalEnabled(wrapper)).toBe(false)
    })

    it('goes back to the backlog without closing anything', async () => {
      const { calls } = setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      await click(wrapper, 'sprint-closing-back')

      expect(closingIds(wrapper)).toEqual([])
      expect(byTestId(wrapper, 'sprint-close-open').exists()).toBe(true)
      expect(closingCalls(calls, 'POST', `/api/teams/${ALPHA.id}/active-sprint/closing`)).toEqual([])
    })
  })

  describe('entries', () => {
    it('requires the done story points and accepts 0', async () => {
      setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      // 204 has no planned story points (added after the start): 0 + 1 = 1, its initial total.
      await enter(wrapper, 204, '0', '1')

      // TASK 175: the violations are the ones of the server, which checks each edit.
      expect(violations(wrapper, 201)).toContain('done_story_points_required')
      expect(finalEnabled(wrapper)).toBe(false)
      expect(violations(wrapper, 204)).toEqual([])
      // 0 done instead of the 3 planned is a modification of the story points (TASK 145).
      await enter(wrapper, 201, '0', '5')
      expect(violations(wrapper, 201)).toEqual(['comment_required'])
    })

    it('asks no comment for a task added during the sprint, whose gap is expected', async () => {
      setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      // 204 was added after the start (no planned story points, initial total 1): 3 + 2 = 5.
      await enter(wrapper, 204, '3', '2')

      expect(byTestId(wrapper, 'closing-revised-204').text()).toBe('5')
      expect(violations(wrapper, 204)).toEqual([])
      expect(byTestId(wrapper, 'closing-comment-204').exists()).toBe(false)
      // The same gap on a planned task still needs a comment.
      await enter(wrapper, 201, '3', '6')
      expect(violations(wrapper, 201)).toEqual(['comment_required'])
      expect(byTestId(wrapper, 'closing-comment-201').exists()).toBe(true)
    })

    it('accepts done story points above the initial total (with a comment)', async () => {
      setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      await enter(wrapper, 202, '4', '0')
      expect(violations(wrapper, 202)).toEqual(['comment_required'])

      await byTestId(wrapper, 'closing-comment-202').setValue('Bigger than expected')
      await settle()
      expect(violations(wrapper, 202)).toEqual([])
    })

    it('requires remaining story points above 0 for a task not Done', async () => {
      setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      await byTestId(wrapper, 'closing-done-201').setValue('3')
      await settle()
      expect(violations(wrapper, 201)).toContain('remaining_story_points_required')

      await byTestId(wrapper, 'closing-remaining-201').setValue('0')
      await settle()
      expect(violations(wrapper, 201)).toContain('remaining_story_points_not_positive')

      await byTestId(wrapper, 'closing-remaining-201').setValue('2')
      await settle()
      expect(violations(wrapper, 201)).toEqual([])
    })

    it('requires 0 remaining story points for a Done task', async () => {
      setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      await enter(wrapper, 202, '2', '1')
      expect(violations(wrapper, 202)).toContain('remaining_story_points_not_zero')

      await enter(wrapper, 202, '2', '0')
      expect(violations(wrapper, 202)).toEqual([])
    })

    it('requires a comment for any modification of the story points', async () => {
      setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)

      // 3 done (the planned story points) + 2 = 5, the initial total: no comment asked.
      await enter(wrapper, 201, '3', '2')
      expect(byTestId(wrapper, 'closing-comment-201').exists()).toBe(false)

      // 2 + 6 = 8 instead of 5: a comment is required.
      await enter(wrapper, 201, '2', '6')
      expect(byTestId(wrapper, 'closing-comment-201').exists()).toBe(true)
      expect(violations(wrapper, 201)).toEqual(['comment_required'])

      await byTestId(wrapper, 'closing-comment-201').setValue('   ')
      await settle()
      expect(violations(wrapper, 201)).toEqual(['comment_required'])

      await byTestId(wrapper, 'closing-comment-201').setValue('Underestimated')
      await settle()
      expect(violations(wrapper, 201)).toEqual([])
    })
  })

  describe('second click on « Terminer sprint »: closing for good', () => {
    async function validated(): Promise<VueWrapper> {
      const wrapper = await openBacklog()
      await openClosing(wrapper)
      await enter(wrapper, 201, '2', '6')
      await byTestId(wrapper, 'closing-comment-201').setValue('Underestimated')
      await enter(wrapper, 202, '2', '0')
      await enter(wrapper, 204, '0', '1')
      expect(finalEnabled(wrapper), 'the server should accept the entries').toBe(true)
      return wrapper
    }

    it('has the server check the page before offering the second click', async () => {
      const { calls } = setup()
      const wrapper = await openBacklog()
      await openClosing(wrapper)
      await enter(wrapper, 201, '3', '2')
      await enter(wrapper, 202, '2', '0')
      // 204 is still missing its remaining story points: the server refuses, the second click is not offered.
      expect(finalEnabled(wrapper)).toBe(false)
      expect(byTestId(wrapper, 'sprint-closing-ready').exists()).toBe(false)

      await enter(wrapper, 204, '0', '1')

      const checks = closingCalls(calls, 'POST', `/api/teams/${ALPHA.id}/active-sprint/closing-validation`)
      // TASK 175: every edit is checked by the server; the last check is the one of the displayed entries.
      expect(checks.length).toBeGreaterThan(0)
      expect(checks.at(-1)!.body).toEqual({
        tasks: [
          { taskId: 201, doneStoryPoints: 3, remainingStoryPoints: 2, comment: null },
          { taskId: 202, doneStoryPoints: 2, remainingStoryPoints: 0, comment: null },
          { taskId: 204, doneStoryPoints: 0, remainingStoryPoints: 1, comment: null },
        ],
      })
      expect(finalEnabled(wrapper)).toBe(true)
      expect(byTestId(wrapper, 'sprint-close-final').text()).toContain('Terminer sprint')
      expect(byTestId(wrapper, 'sprint-closing-ready').text()).toBe('Tout est renseigné : le sprint peut être terminé.')
      // Checking the page does not close the sprint.
      expect(closingCalls(calls, 'POST', '/active-sprint/closing')).toEqual([])
    })

    it('asks for a confirmation saying the sprint cannot be reopened; cancelling closes nothing', async () => {
      const { calls } = setup()
      const wrapper = await validated()

      await click(wrapper, 'sprint-close-final')

      const dialog = byTestId(wrapper, 'confirm-dialog')
      expect(dialog.exists()).toBe(true)
      const consequences = dialog.findAll('[data-testid="confirm-dialog-consequence"]').map((item) => item.text())
      expect(consequences.some((text) => /rouvert|reopen/i.test(text))).toBe(true)

      await click(wrapper, 'confirm-dialog-cancel')

      expect(closingCalls(calls, 'POST', '/active-sprint/closing')).toEqual([])
      expect(closingIds(wrapper)).toEqual([201, 202, 204])
    })

    it('closes the sprint for good on confirmation, with the entries and the comment', async () => {
      const { calls, backend } = setup()
      const wrapper = await validated()

      await click(wrapper, 'sprint-close-final')
      await click(wrapper, 'confirm-dialog-confirm')

      const closings = closingCalls(calls, 'POST', `/api/teams/${ALPHA.id}/active-sprint/closing`)
      expect(closings).toHaveLength(1)
      expect(closings[0].body).toEqual({
        tasks: [
          { taskId: 201, doneStoryPoints: 2, remainingStoryPoints: 6, comment: 'Underestimated' },
          { taskId: 202, doneStoryPoints: 2, remainingStoryPoints: 0, comment: null },
          { taskId: 204, doneStoryPoints: 0, remainingStoryPoints: 1, comment: null },
        ],
        confirmed: true,
      })
      expect(backend.activeSprints[ALPHA.id]).toBeNull()

      const closed = byTestId(wrapper, 'sprint-closed')
      expect(closed.exists()).toBe(true)
      expect(closed.text()).toContain('Sprint 6 - Équipe Alpha')
      // TASK 189: the confirmation says the sprint was closed, not only its name.
      expect(closed.text()).toBe('Sprint « Sprint 6 - Équipe Alpha » clôturé')
      expect(closingIds(wrapper)).toEqual([])
      expect(byTestId(wrapper, 'sprint-close-final').exists()).toBe(false)
    })

    it('cannot be reopened: no closing nor reopening is offered afterwards', async () => {
      const { calls } = setup()
      const wrapper = await validated()
      await click(wrapper, 'sprint-close-final')
      await click(wrapper, 'confirm-dialog-confirm')

      // The team has no active sprint any more: a new one can be started.
      expect(byTestId(wrapper, 'sprint-start-open').exists()).toBe(true)
      expect(byTestId(wrapper, 'sprint-close-open').exists()).toBe(false)
      expect(view(wrapper).find('[data-testid*="reopen"]').exists()).toBe(false)
      expect(closingCalls(calls, 'POST', `/api/teams/${ALPHA.id}/active-sprint/closing`)).toHaveLength(1)
    })
  })
})

describe('BacklogView: the sprint closing is a page of its own', () => {
  async function openApp(path: string): Promise<{ wrapper: VueWrapper; router: Router }> {
    const app = await mountApp(path)
    mounted.push(app.wrapper)
    await settle()
    return app
  }

  const shown = (wrapper: VueWrapper, testId: string) => wrapper.find(`[data-testid="${testId}"]`).exists()

  it('« Terminer sprint » leaves the backlog for the closing page of the team', async () => {
    setup()
    const { wrapper, router } = await openApp('/backlog')

    await click(wrapper, 'sprint-close-open')

    expect(router.currentRoute.value.path).toBe(`/teams/${ALPHA.id}/sprint-closing`)
    expect(shown(wrapper, 'view-sprint-closing')).toBe(true)
    expect(shown(wrapper, 'view-backlog')).toBe(false)
    expect(wrapper.get('[data-testid="view-sprint-closing"] h1').text()).toContain('Sprint 6 - Équipe Alpha')
    expect(closingIds(wrapper)).toEqual([201, 202, 204])
  })

  it('opens directly from its URL', async () => {
    setup()
    const { wrapper } = await openApp(`/teams/${ALPHA.id}/sprint-closing`)

    expect(closingIds(wrapper)).toEqual([201, 202, 204])
  })

  it('« Retour » goes back to the backlog without closing anything', async () => {
    const { calls } = setup()
    const { wrapper, router } = await openApp(`/teams/${ALPHA.id}/sprint-closing`)

    await click(wrapper, 'sprint-closing-back')

    expect(router.currentRoute.value.path).toBe('/backlog')
    expect(shown(wrapper, 'view-backlog')).toBe(true)
    expect(shown(wrapper, 'sprint-closed')).toBe(false)
    expect(closingCalls(calls, 'POST', `/api/teams/${ALPHA.id}/active-sprint/closing`)).toEqual([])
  })

  it('returns to the backlog once the sprint is closed, announcing it there once', async () => {
    setup()
    const { wrapper, router } = await openApp(`/teams/${ALPHA.id}/sprint-closing`)
    await enterValidEntries(wrapper)
    await click(wrapper, 'sprint-close-final')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(router.currentRoute.value.path).toBe('/backlog')
    expect(byTestId(wrapper, 'sprint-closed').text()).toBe('Sprint « Sprint 6 - Équipe Alpha » clôturé')

    await router.push('/kanban')
    await settle()
    await router.push('/backlog')
    await settle()
    expect(shown(wrapper, 'sprint-closed')).toBe(false)
  })

  it('shows the refusal of the server when the team has no active sprint', async () => {
    setup({ alphaActive: false })
    const { wrapper } = await openApp(`/teams/${ALPHA.id}/sprint-closing`)

    expect(byTestId(wrapper, 'sprint-closing-error').exists()).toBe(true)
    expect(shown(wrapper, 'sprint-closing-panel')).toBe(false)
  })
})
