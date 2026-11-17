import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam, type RecordedCall } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend, type FakeSprintStartBackend } from '../testing/fakeSprintStartBackend'

/**
 * TASK 185: the sprint start and the addition to the active sprint follow the verdict of the
 * server and cannot be sent twice. Fake API: src/testing/fakeSprintStartBackend.ts (canStart and
 * plannedViolation of POST /api/teams/{id}/sprint-start-validation computed like
 * App\Service\Sprint\SprintStartValidationResult).
 *
 * Contract (inside data-testid="view-backlog"):
 * - Validation step (SprintStartValidation): each task with a plannedViolation of the server
 *   ("negative" | "missing" | "exceeds_estimate") shows it in `start-planned-violation-<id>`
 *   (attribute data-violation = the code, French text). The trigger `sprint-start` is disabled
 *   while the server answers canStart: false, whatever the missing story points confirmation
 *   `sprint-missing-sp-confirm` (the confirmation alone still enables it when it is the only
 *   reason, see BacklogView.sprintStartConfirm.spec.ts).
 * - Start: the confirmation (`confirm-dialog-confirm`) waits for the POST /api/teams/{id}/sprints
 *   answer: meanwhile the prompt stays open with its confirm button disabled and the trigger
 *   `sprint-start` is disabled; a single POST is sent whatever the clicks. A refusal is shown in
 *   the prompt (`confirmed-action-error`), which stays open.
 * - Addition to the active sprint: while the POST /api/teams/{id}/active-sprint/tasks of a task is
 *   pending, its `backlog-add-to-sprint` button is disabled (the other tasks' are not); a single
 *   POST is sent, and no error is shown.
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
  return wrapper.find('[data-testid="view-backlog"]')
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const element = view(wrapper).find(`[data-testid="${testId}"]`)
  expect(element.exists(), testId).toBe(true)
  await element.trigger('click')
  await settle()
}

/**
 * Holds the requests matching (method, path) until release() is called: they reach the fake
 * backend (and its recorded calls) only then.
 */
function hold(method: string, path: string): { release: () => void } {
  let release: () => void = () => {}
  const gate = new Promise<void>((resolve) => {
    release = resolve
  })
  const previous = globalThis.fetch
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      if ((init?.method ?? 'GET').toUpperCase() === method && url.split('?')[0] === path) {
        await gate
      }
      return previous(input, init)
    }),
  )
  return { release: () => release() }
}

describe('BacklogView: the sprint start follows the verdict of the server (TASK 185)', () => {
  /** Alpha (top first): 201 R 6sp, 202 R 5sp, 204 R no sp. */
  function setup(): { backend: FakeSprintStartBackend; calls: RecordedCall[] } {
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
    })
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

  /** Another user lowers the estimate of a task between the preparation and the validation. */
  function lowerEstimate(backend: FakeSprintStartBackend, taskId: number, storyPoints: number): void {
    const task = backend.backlogs[ALPHA.id].find((t) => Number(t.id) === taskId)!
    task.storyPoints = storyPoints
  }

  function startCalls(calls: RecordedCall[]): RecordedCall[] {
    return calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/sprints`)
  }

  it('shows the planned violation of the server and disables the start when it refuses it', async () => {
    const { backend, calls } = setup()
    const wrapper = await prepare(202)
    lowerEstimate(backend, 202, 2)

    await click(wrapper, 'sprint-preparation-continue')

    const violation = view(wrapper).find('[data-testid="start-planned-violation-202"]')
    expect(violation.exists()).toBe(true)
    expect(violation.attributes('data-violation')).toBe('exceeds_estimate')
    expect(violation.text()).toContain('estimation')
    expect(violation.text()).not.toContain('exceeds')
    expect(view(wrapper).find('[data-testid="start-planned-violation-201"]').exists()).toBe(false)

    const start = view(wrapper).find('[data-testid="sprint-start"]')
    expect(start.attributes('disabled')).toBeDefined()
    await start.trigger('click')
    await settle()
    expect(view(wrapper).find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(startCalls(calls)).toEqual([])
  })

  it('keeps the start disabled when the missing story points are confirmed but the server still refuses', async () => {
    const { backend, calls } = setup()
    const wrapper = await prepare(204)
    lowerEstimate(backend, 202, 2)

    await click(wrapper, 'sprint-preparation-continue')
    expect(view(wrapper).find('[data-testid="sprint-missing-sp-warning"]').text()).toContain('Logout link')
    await view(wrapper).find('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
    await settle()

    expect(view(wrapper).find('[data-testid="start-planned-violation-202"]').attributes('data-violation')).toBe('exceeds_estimate')
    expect(view(wrapper).find('[data-testid="sprint-start"]').attributes('disabled')).toBeDefined()
    expect(startCalls(calls)).toEqual([])
  })

  it('sends a single start while the first one is pending, the prompt staying open meanwhile', async () => {
    const { calls } = setup()
    const wrapper = await prepare(202)
    await click(wrapper, 'sprint-preparation-continue')
    const pending = hold('POST', `/api/teams/${ALPHA.id}/sprints`)

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    const dialog = view(wrapper).find('[data-testid="confirm-dialog"]')
    expect(dialog.exists()).toBe(true)
    expect(dialog.find('[data-testid="confirm-dialog-confirm"]').attributes('disabled')).toBeDefined()
    expect(view(wrapper).find('[data-testid="sprint-start"]').attributes('disabled')).toBeDefined()

    await view(wrapper).find('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await view(wrapper).find('[data-testid="sprint-start"]').trigger('click')
    await settle()

    pending.release()
    await settle()

    expect(startCalls(calls)).toHaveLength(1)
    expect(view(wrapper).find('[data-testid="sprint-started-name"]').text()).toContain('Sprint 1 - Équipe Alpha')
    expect(view(wrapper).find('[data-testid="sprint-start-panel"]').exists()).toBe(false)
  })

  it('shows a refused start in the prompt, which stays open', async () => {
    const { backend, calls } = setup()
    backend.startFailure = { status: 409, error: 'The team already has an active sprint.' }
    const wrapper = await prepare(202)
    await click(wrapper, 'sprint-preparation-continue')

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(startCalls(calls)).toHaveLength(1)
    const dialog = view(wrapper).find('[data-testid="confirm-dialog"]')
    expect(dialog.exists()).toBe(true)
    expect(dialog.find('[data-testid="confirmed-action-error"]').text()).toContain('The team already has an active sprint.')
    expect(view(wrapper).find('[data-testid="sprint-started-name"]').exists()).toBe(false)
  })
})

describe('BacklogView: a single addition to the active sprint per click (TASK 185)', () => {
  /** Alpha (active sprint): 401 R, 404 R. */
  function setup(): { backend: FakeSprintStartBackend; calls: RecordedCall[] } {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    const backlogs = {
      [ALPHA.id]: [
        backlogTask(401, ALPHA, { title: 'Ready task', backlogPosition: 0, readyForWork: true, storyPoints: 3 }),
        backlogTask(404, ALPHA, { title: 'Other ready task', backlogPosition: 30, readyForWork: true, storyPoints: 1 }),
      ],
    }
    installBacklogBackend({ teams: [ALPHA], backlogs })
    return installSprintStartBackend({
      teams: [ALPHA],
      teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: true }],
      backlogs,
    })
  }

  function addButton(wrapper: VueWrapper, taskId: number): DOMWrapper<Element> {
    return view(wrapper).find(`[data-testid="backlog-task"][data-task-id="${taskId}"] [data-testid="backlog-add-to-sprint"]`)
  }

  it('disables the button of the task while its addition is pending and sends one POST', async () => {
    const { calls } = setup()
    const { wrapper } = await mountApp('/backlog')
    mounted.push(wrapper)
    await settle()
    const pending = hold('POST', `/api/teams/${ALPHA.id}/active-sprint/tasks`)

    await addButton(wrapper, 401).trigger('click')
    await settle()

    expect(addButton(wrapper, 401).attributes('disabled')).toBeDefined()
    expect(addButton(wrapper, 404).attributes('disabled')).toBeUndefined()

    await addButton(wrapper, 401).trigger('click')
    await addButton(wrapper, 401).trigger('click')
    await settle()

    pending.release()
    await settle()

    const additions = calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${ALPHA.id}/active-sprint/tasks`)
    expect(additions).toHaveLength(1)
    expect(view(wrapper).find('[data-testid="backlog-sprint-add-error"]').exists()).toBe(false)
    expect(view(wrapper).find('[data-testid="backlog-sprint-add-message"]').text()).toContain('Ready task')
  })
})
