import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend, type FakeSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { installSprintClosingBackend, type FakeActiveSprint } from '../testing/fakeSprintClosingBackend'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 186: the backlog screen never keeps stale lists nor stale messages.
 *
 * 1. Every move reloads both lists: a move in the sprint selection (`move-up-<id>` /
 *    `move-down-<id>`) reloads the main backlog rows too, and a move of the main backlog
 *    (`backlog-move-top` / `backlog-move-bottom`) reloads the sprint selection when it is open.
 * 2. A start refused with 409 {"code": "sprint_selection_changed"} (TASK 164) goes back to the
 *    selection step with the reloaded backlog, and shows the API message in `sprint-start-error`.
 * 3. A refused move reloads the lists too (the API message stays in `backlog-move-error`, or in
 *    `sprint-start-error` for a move of the selection).
 * 4. A refused check of the closing page shows no summary (no `sprint-closing-error` nor
 *    `sprint-closing-violations`): the fields concerned are highlighted (aria-invalid="true") until
 *    the server accepts their value.
 * 5. Switching the team in the header closes the closing page and clears the messages of the
 *    previous team: `backlog-sprint-add-message`, `backlog-sprint-add-error`, `backlog-move-error`,
 *    `sprint-started-name`, `sprint-closed`.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }

type Json = Record<string, unknown>

/** Alpha (top first): 201 R 6sp, 202 R 5sp, 204 R no sp, 203 not ready 3sp. Beta: 301. */
function backlogs(): Record<number, Json[]> {
  return {
    [ALPHA.id]: [
      backlogTask(201, ALPHA, { title: 'Login page', backlogPosition: 0, readyForWork: true, storyPoints: 6 }),
      backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
      backlogTask(204, ALPHA, { title: 'Logout link', backlogPosition: 20, readyForWork: true, storyPoints: null }),
      backlogTask(203, ALPHA, { title: 'Not ready yet', backlogPosition: 30, readyForWork: false, storyPoints: 3 }),
    ],
    [BETA.id]: [backlogTask(301, BETA, { title: 'Beta work', backlogPosition: 0, readyForWork: true, storyPoints: 2 })],
  }
}

function setup(overrides: Partial<FakeSprintStartBackend> = {}) {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  const shared = backlogs()
  installBacklogBackend({ teams: [ALPHA, BETA], backlogs: shared })
  const start = installSprintStartBackend({
    teams: [ALPHA, BETA],
    teamOptions: [
      { id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: false },
      { id: BETA.id, name: BETA.name, member: true, hasActiveSprint: false },
    ],
    backlogs: shared,
    ...overrides,
  })
  return { backlogs: shared, start }
}

/** Alpha has an active sprint (201 in progress, planned 3, initial 5) and 202 Ready in its backlog. */
function setupActiveSprint() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  const sprint: FakeActiveSprint = {
    id: 40,
    number: 6,
    name: 'Sprint 6 - Équipe Alpha',
    startedAt: '2026-10-27T08:00:00.000+00:00',
    items: [
      {
        task: backlogTask(201, ALPHA, { title: 'Login page', status: 'in_progress', storyPoints: 5, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 3,
        initialTotalStoryPoints: 5,
        addedAfterStart: false,
      },
    ],
  }
  const shared: Record<number, Json[]> = {
    [ALPHA.id]: [
      { ...sprint.items[0].task, backlogPosition: 0 },
      backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
      backlogTask(205, ALPHA, { title: 'Refused addition', backlogPosition: 20, readyForWork: true, storyPoints: 1 }),
    ],
    [BETA.id]: [backlogTask(301, BETA, { title: 'Beta work', backlogPosition: 0, readyForWork: true, storyPoints: 2 })],
  }
  installBacklogBackend({ teams: [ALPHA, BETA], backlogs: shared })
  installSprintStartBackend({
    teams: [ALPHA, BETA],
    teamOptions: [
      { id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: true },
      { id: BETA.id, name: BETA.name, member: true, hasActiveSprint: false },
    ],
    backlogs: shared,
    additionRefusals: { 205: { error: 'The type is not allowed in the sprint.', violation: 'type_rule' } },
  })
  installSprintClosingBackend({ teams: [ALPHA, BETA], activeSprints: { [ALPHA.id]: sprint }, closedSprints: {} })
  return { backlogs: shared }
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

async function open(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  return wrapper
}

function find(wrapper: VueWrapper, testId: string): DOMWrapper<Element> {
  return wrapper.find(SHOWN_VIEW).find(`[data-testid="${testId}"]`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const element = find(wrapper, testId)
  expect(element.exists(), testId).toBe(true)
  await element.trigger('click')
  await settle()
}

async function type(wrapper: VueWrapper, testId: string, value: string): Promise<void> {
  const field = find(wrapper, testId)
  expect(field.exists(), testId).toBe(true)
  await field.setValue(value)
  await settle()
}

async function switchTeam(wrapper: VueWrapper, teamId: number): Promise<void> {
  await wrapper.get('[data-testid="team-switcher"]').setValue(String(teamId))
  await settle()
}

function backlogIds(wrapper: VueWrapper): number[] {
  return wrapper
    .find('[data-testid="view-backlog"]')
    .findAll('[data-testid="backlog-task"]')
    .map((row) => Number(row.attributes('data-task-id')))
}

function selectionIds(wrapper: VueWrapper): number[] {
  return wrapper
    .find('[data-testid="sprint-start-panel"]')
    .findAll('[data-testid^="sprint-task-"]')
    .map((item) => Number(item.attributes('data-testid')!.replace('sprint-task-', '')))
    .filter((id) => Number.isInteger(id))
}

async function openSelection(wrapper: VueWrapper): Promise<void> {
  await click(wrapper, 'sprint-start-open')
  await find(wrapper, 'sprint-team-select').setValue(String(ALPHA.id))
  await settle()
  expect(selectionIds(wrapper)).toEqual([201, 202, 204, 203])
}

async function moveFromMenu(wrapper: VueWrapper, taskId: number, action: 'backlog-move-top' | 'backlog-move-bottom', meanwhile: () => void = () => undefined): Promise<void> {
  const row = wrapper
    .find('[data-testid="view-backlog"]')
    .findAll('[data-testid="backlog-task"]')
    .find((r) => Number(r.attributes('data-task-id')) === taskId)
  expect(row, `row of task ${taskId}`).toBeDefined()
  await row!.get('[data-testid="backlog-task-menu-button"]').trigger('click')
  await settle()
  meanwhile()
  await click(wrapper, action)
}

describe('TASK 186 (1): every move reloads both lists', () => {
  it('a move in the sprint selection reloads the main backlog too', async () => {
    setup()
    const wrapper = await open()
    await openSelection(wrapper)
    expect(backlogIds(wrapper)).toEqual([201, 202, 204, 203])

    await click(wrapper, 'move-down-201')

    expect(selectionIds(wrapper)).toEqual([202, 201, 204, 203])
    expect(backlogIds(wrapper)).toEqual([202, 201, 204, 203])
  })

  it('a move of the main backlog reloads the open sprint selection', async () => {
    setup()
    const wrapper = await open()
    await openSelection(wrapper)

    await moveFromMenu(wrapper, 201, 'backlog-move-bottom')

    expect(backlogIds(wrapper)).toEqual([202, 204, 203, 201])
    expect(selectionIds(wrapper)).toEqual([202, 204, 203, 201])
  })
})

describe('TASK 186 (2): start refused because the selection changed', () => {
  it('goes back to the selection step with the reloaded backlog and shows the message', async () => {
    const message = 'The selected tasks are no longer the top of the team backlog down to the last one: select the tasks again.'
    const { backlogs: shared, start } = setup()
    const wrapper = await open()
    await openSelection(wrapper)
    await click(wrapper, 'sprint-task-202')
    await click(wrapper, 'sprint-selection-continue')
    await click(wrapper, 'sprint-preparation-continue')
    expect(find(wrapper, 'sprint-start').exists()).toBe(true)

    // Meanwhile another user puts 204 at the top of the backlog: the server refuses the start.
    shared[ALPHA.id].find((task) => task.id === 204)!.backlogPosition = -10
    start.backend.startFailure = { status: 409, error: message, code: 'sprint_selection_changed' }
    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(find(wrapper, 'confirm-dialog').exists()).toBe(false)
    expect(find(wrapper, 'sprint-selection-continue').exists()).toBe(true)
    expect(selectionIds(wrapper)).toEqual([204, 201, 202, 203])
    // TASK 188: the code is shown in French.
    expect(find(wrapper, 'sprint-start-error').text()).toContain("Les tâches sélectionnées ne sont plus le haut du backlog de l'équipe")
    expect(find(wrapper, 'sprint-start-error').text()).not.toContain(message)
    expect(find(wrapper, 'sprint-started-name').exists()).toBe(false)
  })
})

describe('TASK 186 (3): a refused move reloads the lists', () => {
  it('a refused move of the main backlog reloads the rows and keeps the message', async () => {
    const { backlogs: shared } = setup()
    const wrapper = await open()
    expect(backlogIds(wrapper)).toEqual([201, 202, 204, 203])

    // Meanwhile (menu open) 202 entered an active sprint: the server refuses its move (409).
    await moveFromMenu(wrapper, 202, 'backlog-move-top', () => {
      shared[ALPHA.id].find((task) => task.id === 202)!.inActiveSprint = true
    })

    expect(find(wrapper, 'backlog-move-error').text()).toContain('active sprint')
    // 202 stays listed in the backlog, now marked « Dans le sprint ».
    expect(backlogIds(wrapper)).toEqual([201, 202, 204, 203])
    expect(find(wrapper, 'backlog-task-in-sprint').exists()).toBe(true)
  })

  it('a refused move of the sprint selection reloads the lists and keeps the message', async () => {
    const { backlogs: shared } = setup()
    const wrapper = await open()
    await openSelection(wrapper)

    shared[ALPHA.id].find((task) => task.id === 202)!.inActiveSprint = true
    await click(wrapper, 'move-up-202')

    expect(find(wrapper, 'sprint-start-error').text()).toContain('active sprint')
    expect(selectionIds(wrapper)).toEqual([201, 204, 203])
    expect(backlogIds(wrapper)).toEqual([201, 202, 204, 203])
  })
})

describe('TASK 186 (4): a refused check highlights the fields, no summary of the errors', () => {
  const invalid = (wrapper: VueWrapper, testId: string) => find(wrapper, testId).attributes('aria-invalid') === 'true'

  async function failedCheck(): Promise<VueWrapper> {
    setupActiveSprint()
    const wrapper = await open()
    // The initial entries are checked silently: nothing is highlighted before the first edit.
    await click(wrapper, 'sprint-close-open')
    expect(invalid(wrapper, 'closing-done-201')).toBe(false)
    expect(find(wrapper, 'sprint-close-final').attributes('disabled')).toBeDefined()
    // An edit leaving the entries incomplete: the server refuses them, the fields are highlighted.
    await type(wrapper, 'closing-done-201', '')
    expect(invalid(wrapper, 'closing-done-201')).toBe(true)
    expect(invalid(wrapper, 'closing-remaining-201')).toBe(true)
    return wrapper
  }

  it('shows no summary: neither a global error nor a list of the violations', async () => {
    const wrapper = await failedCheck()

    expect(find(wrapper, 'sprint-closing-error').exists()).toBe(false)
    expect(find(wrapper, 'sprint-closing-violations').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('La page de clôture comporte des erreurs.')
  })

  it('stops highlighting a field once the server accepts its value', async () => {
    const wrapper = await failedCheck()

    await type(wrapper, 'closing-done-201', '3')

    expect(invalid(wrapper, 'closing-done-201')).toBe(false)
    expect(invalid(wrapper, 'closing-remaining-201')).toBe(true)
  })

  it('leaves the page with « Retour »', async () => {
    const wrapper = await failedCheck()

    await click(wrapper, 'sprint-closing-back')

    expect(find(wrapper, 'sprint-closing-panel').exists()).toBe(false)
  })
})

describe('TASK 186 (5): switching the team resets the sprint state and the messages', () => {
  it('closes the closing page of the previous team and clears its messages', async () => {
    setupActiveSprint()
    const wrapper = await open()
    // An edit leaving the entries incomplete: the server refuses them, the fields are highlighted.
    await click(wrapper, 'sprint-close-open')
    expect(find(wrapper, 'sprint-closing-panel').exists()).toBe(true)
    await type(wrapper, 'closing-done-201', '')
    expect(find(wrapper, 'closing-done-201').attributes('aria-invalid')).toBe('true')

    await switchTeam(wrapper, BETA.id)

    expect(backlogIds(wrapper)).toEqual([301])
    expect(find(wrapper, 'sprint-closing-panel').exists()).toBe(false)
    expect(find(wrapper, 'sprint-closing-error').exists()).toBe(false)
    expect(find(wrapper, 'sprint-closing-violations').exists()).toBe(false)
  })

  it('clears the active sprint addition message', async () => {
    setupActiveSprint()
    const wrapper = await open()
    const row = wrapper.findAll('[data-testid="backlog-task"]').find((r) => r.attributes('data-task-id') === '202')!
    await row.get('[data-testid="backlog-add-to-sprint"]').trigger('click')
    await settle()
    expect(find(wrapper, 'backlog-sprint-add-message').exists()).toBe(true)

    await switchTeam(wrapper, BETA.id)

    expect(find(wrapper, 'backlog-sprint-add-message').exists()).toBe(false)
  })

  it('clears the active sprint addition error', async () => {
    setupActiveSprint()
    const wrapper = await open()
    const row = wrapper.findAll('[data-testid="backlog-task"]').find((r) => r.attributes('data-task-id') === '205')!
    await row.get('[data-testid="backlog-add-to-sprint"]').trigger('click')
    await settle()
    expect(find(wrapper, 'backlog-sprint-add-error').exists()).toBe(true)

    await switchTeam(wrapper, BETA.id)

    expect(find(wrapper, 'backlog-sprint-add-error').exists()).toBe(false)
  })

  it('clears the move error', async () => {
    const { backlogs: shared } = setup()
    const wrapper = await open()
    await moveFromMenu(wrapper, 202, 'backlog-move-top', () => {
      shared[ALPHA.id].find((task) => task.id === 202)!.inActiveSprint = true
    })
    expect(find(wrapper, 'backlog-move-error').exists()).toBe(true)

    await switchTeam(wrapper, BETA.id)

    expect(find(wrapper, 'backlog-move-error').exists()).toBe(false)
  })

  it('clears the name of the sprint started for the previous team', async () => {
    setup()
    const wrapper = await open()
    await openSelection(wrapper)
    await click(wrapper, 'sprint-task-202')
    await click(wrapper, 'sprint-selection-continue')
    await click(wrapper, 'sprint-preparation-continue')
    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')
    expect(find(wrapper, 'sprint-started-name').text()).toContain('Sprint 1 - Équipe Alpha')

    await switchTeam(wrapper, BETA.id)

    expect(find(wrapper, 'sprint-started-name').exists()).toBe(false)
  })

  it('clears the name of the sprint closed for the previous team', async () => {
    setupActiveSprint()
    const wrapper = await open()
    await click(wrapper, 'sprint-close-open')
    await type(wrapper, 'closing-done-201', '3')
    await type(wrapper, 'closing-remaining-201', '2')
    await click(wrapper, 'sprint-close-final')
    await click(wrapper, 'confirm-dialog-confirm')
    expect(find(wrapper, 'sprint-closed').exists()).toBe(true)

    await switchTeam(wrapper, BETA.id)

    expect(find(wrapper, 'sprint-closed').exists()).toBe(false)
  })
})
