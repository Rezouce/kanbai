import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { installSprintClosingBackend, type FakeActiveSprint } from '../testing/fakeSprintClosingBackend'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 146: the definitive closing never sends stale values. Every entry is checked by the server as
 * it is entered; once the server accepts the entries, the final « Terminer sprint »
 * (`sprint-close-final`) is enabled. Any modification of an entry (done, remaining, comment)
 * disables it again until the server has answered for the new entries, and the body of
 * POST /api/teams/{id}/active-sprint/closing is then what is displayed.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

/** 201 in progress (planned 3, initial 5), 202 Done (planned 2, initial 2). */
function activeSprint(): FakeActiveSprint {
  return {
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
      {
        task: backlogTask(202, ALPHA, { title: 'Signup page', status: 'done', storyPoints: 2, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 2,
        initialTotalStoryPoints: 2,
        addedAfterStart: false,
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

async function type(wrapper: VueWrapper, testId: string, value: string): Promise<void> {
  const field = byTestId(wrapper, testId)
  expect(field.exists(), `${testId} should be shown`).toBe(true)
  await field.setValue(value)
  await settle()
}

function finalEnabled(wrapper: VueWrapper): boolean {
  const button = byTestId(wrapper, 'sprint-close-final')
  expect(button.exists(), 'sprint-close-final should be shown').toBe(true)
  return button.attributes('disabled') === undefined
}

/**
 * Holds the answers of POST .../closing-validation until release() is called: the state of the
 * page between an edit and the answer of the server can then be observed.
 */
function holdValidations(): { release: () => void } {
  const current = globalThis.fetch
  const held: Array<() => void> = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      if (url.split('?')[0].endsWith('/active-sprint/closing-validation')) {
        await new Promise<void>((resolve) => held.push(resolve))
      }
      return current(input, init)
    }),
  )
  return { release: () => held.splice(0).forEach((resolve) => resolve()) }
}

/** Opens the closing, enters valid values (201: 4 + 2, modified, commented): the server accepts them. */
async function checked(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  await click(wrapper, 'sprint-close-open')
  await type(wrapper, 'closing-done-201', '4')
  await type(wrapper, 'closing-remaining-201', '2')
  await type(wrapper, 'closing-comment-201', 'Underestimated')
  await type(wrapper, 'closing-done-202', '2')
  await type(wrapper, 'closing-remaining-202', '0')
  expect(finalEnabled(wrapper), 'the check should succeed').toBe(true)
  return wrapper
}

async function finalize(wrapper: VueWrapper): Promise<void> {
  await click(wrapper, 'sprint-close-final')
  await click(wrapper, 'confirm-dialog-confirm')
}

function closings(calls: { method: string; url: string; body?: unknown }[]) {
  return calls.filter((call) => call.method === 'POST' && call.url.endsWith(`/api/teams/${ALPHA.id}/active-sprint/closing`))
}

describe('BacklogView: the sprint closing never sends stale values (TASK 146)', () => {
  it.each([
    ['done', 'closing-done-201', '5'],
    ['remaining', 'closing-remaining-201', '1'],
    ['comment', 'closing-comment-201', 'Scope grew'],
  ])('disables the final Terminer sprint once the %s value is modified, until the server answers', async (_, testId, value) => {
    const { calls } = setup()
    const wrapper = await checked()
    const { release } = holdValidations()

    await byTestId(wrapper, testId).setValue(value)
    await settle()

    expect(finalEnabled(wrapper)).toBe(false)
    expect(byTestId(wrapper, 'sprint-closing-ready').exists()).toBe(false)
    // A click on the disabled button opens nothing and closes nothing.
    await byTestId(wrapper, 'sprint-close-final').trigger('click')
    await settle()
    expect(byTestId(wrapper, 'confirm-dialog').exists()).toBe(false)
    expect(closings(calls)).toEqual([])

    release()
    await settle()
    expect(finalEnabled(wrapper)).toBe(true)
    expect(closings(calls)).toEqual([])
  })

  it('sends the displayed values once checked again', async () => {
    const { calls } = setup()
    const wrapper = await checked()
    await type(wrapper, 'closing-done-201', '5')
    await type(wrapper, 'closing-remaining-201', '1')
    await type(wrapper, 'closing-comment-201', 'Scope grew')
    expect(finalEnabled(wrapper), 'the server should accept the new entries').toBe(true)

    await finalize(wrapper)

    expect(closings(calls)).toHaveLength(1)
    expect(closings(calls)[0].body).toMatchObject({
      tasks: [
        { taskId: 201, doneStoryPoints: 5, remainingStoryPoints: 1, comment: 'Scope grew' },
        { taskId: 202, doneStoryPoints: 2, remainingStoryPoints: 0, comment: null },
      ],
    })
  })

  it('still closes with the checked values when nothing is modified', async () => {
    const { calls, backend } = setup()
    const wrapper = await checked()

    await finalize(wrapper)

    expect(closings(calls)).toHaveLength(1)
    expect(closings(calls)[0].body).toMatchObject({
      tasks: [
        { taskId: 201, doneStoryPoints: 4, remainingStoryPoints: 2, comment: 'Underestimated' },
        { taskId: 202, doneStoryPoints: 2, remainingStoryPoints: 0, comment: null },
      ],
    })
    expect(backend.activeSprints[ALPHA.id]).toBeNull()
    expect(byTestId(wrapper, 'sprint-closed').exists()).toBe(true)
  })
})
