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
 * TASK 184: the active sprint of an archived team can be closed from the backlog.
 *
 * Decision (Kanbai.md §15, default rule): archiving a team with an active sprint stays possible;
 * the backlog reads the sprint state of the displayed team from
 * GET /api/sprints/team-options?includeArchived=1 (archived teams included), while the sprint
 * start keeps offering the active teams only (GET /api/sprints/team-options, no parameter).
 *
 * DOM contract (inside data-testid="view-backlog"):
 * - archived team selected in the header with an active sprint: `sprint-close-open`
 *   (« Terminer sprint ») is offered and the whole closing goes through; « Nouvelle tâche » and
 *   « Démarrer un sprint » stay hidden (TASK 150);
 * - the sprint start team list (`sprint-team-select`) never lists an archived team;
 * - when the sprint state cannot be loaded, `sprint-state-error` (role="alert") says so
 *   (« Impossible de charger l'état du sprint »), `sprint-close-open` is not offered, and the
 *   backlog itself is still shown.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const LEGACY: FakeTeam = { id: 3, name: 'Équipe Legacy', archived: true }

const ALICE = { id: 11, name: 'Alice', avatar: null }

function legacySprint(): FakeActiveSprint {
  return {
    id: 70,
    number: 4,
    name: 'Sprint 4 - Équipe Legacy',
    startedAt: '2026-10-27T08:00:00.000+00:00',
    items: [
      {
        task: backlogTask(501, LEGACY, { title: 'Legacy export', status: 'done', storyPoints: 2, assignees: [ALICE], inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 2,
        initialTotalStoryPoints: 2,
        addedAfterStart: false,
      },
    ],
  }
}

function setup(selectedTeamId: number) {
  installAccountBackend({ selectedTeamId, teams: [ALPHA, LEGACY] })
  const sprint = legacySprint()
  const backlogs = {
    [ALPHA.id]: [backlogTask(101, ALPHA, { title: 'Alpha ready', backlogPosition: 0, readyForWork: true, storyPoints: 1 })],
    [LEGACY.id]: [
      ...sprint.items.map((item, index) => ({ ...item.task, backlogPosition: index * 10 })),
      backlogTask(502, LEGACY, { title: 'Legacy leftover', backlogPosition: 100, readyForWork: true, storyPoints: 3 }),
    ],
  }
  installBacklogBackend({ teams: [ALPHA, LEGACY], backlogs })
  const start = installSprintStartBackend({
    teams: [ALPHA, LEGACY],
    teamOptions: [
      { id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: false },
      { id: LEGACY.id, name: LEGACY.name, member: true, hasActiveSprint: true, archived: true },
    ],
    backlogs,
  })
  return installSprintClosingBackend({
    teamOptions: start.backend.teamOptions,
    teams: [ALPHA, LEGACY],
    activeSprints: { [ALPHA.id]: null, [LEGACY.id]: sprint },
    closedSprints: {},
  })
}

/** Every GET /api/sprints/team-options (with or without query string) fails with a 500. */
function failTeamOptions(): void {
  const previous = globalThis.fetch
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      if (url.split('?')[0] === '/api/sprints/team-options') {
        return new Response(JSON.stringify({ error: 'Boom.' }), { status: 500, headers: { 'Content-Type': 'application/json' } })
      }
      return previous(input, init)
    }),
  )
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

describe('BacklogView: active sprint of an archived team (TASK 184)', () => {
  it('offers « Terminer sprint » for an archived team with an active sprint, without task creation nor sprint start', async () => {
    setup(LEGACY.id)
    const wrapper = await openBacklog()

    const button = byTestId(wrapper, 'sprint-close-open')
    expect(button.exists()).toBe(true)
    expect(button.text()).toContain('Terminer sprint')
    expect(byTestId(wrapper, 'task-create-open').exists()).toBe(false)
    expect(byTestId(wrapper, 'sprint-start-open').exists()).toBe(false)
  })

  it('closes the sprint of the archived team through the usual two steps', async () => {
    const { calls } = setup(LEGACY.id)
    const wrapper = await openBacklog()

    await click(wrapper, 'sprint-close-open')
    expect(byTestId(wrapper, 'closing-item-501').exists()).toBe(true)
    await byTestId(wrapper, 'closing-done-501').setValue('2')
    await byTestId(wrapper, 'closing-remaining-501').setValue('0')
    await settle()
    // The server accepts the entries: the second « Terminer sprint » is enabled.
    expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled')).toBeUndefined()
    await click(wrapper, 'sprint-close-final')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(
      calls.filter((call) => call.method === 'POST' && call.url === `/api/teams/${LEGACY.id}/active-sprint/closing`),
    ).toHaveLength(1)
    expect(byTestId(wrapper, 'sprint-closed').text()).toContain('Sprint 4 - Équipe Legacy')
    expect(byTestId(wrapper, 'sprint-close-open').exists()).toBe(false)
  })

  it('never lists an archived team in the sprint start', async () => {
    setup(ALPHA.id)
    const wrapper = await openBacklog()

    expect(byTestId(wrapper, 'sprint-close-open').exists()).toBe(false)
    await click(wrapper, 'sprint-start-open')

    const values = view(wrapper)
      .findAll('select[data-testid="sprint-team-select"] option')
      .map((option) => option.attributes('value'))
    expect(values).toContain(String(ALPHA.id))
    expect(values).not.toContain(String(LEGACY.id))
  })

  it('shows an error when the sprint state cannot be loaded, and still shows the backlog', async () => {
    setup(LEGACY.id)
    failTeamOptions()
    const wrapper = await openBacklog()

    const error = byTestId(wrapper, 'sprint-state-error')
    expect(error.exists()).toBe(true)
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain("Impossible de charger l'état du sprint")
    expect(byTestId(wrapper, 'sprint-close-open').exists()).toBe(false)
    expect(view(wrapper).text()).toContain('Legacy leftover')
  })

  it('shows the same error for an active team', async () => {
    setup(ALPHA.id)
    failTeamOptions()
    const wrapper = await openBacklog()

    expect(byTestId(wrapper, 'sprint-state-error').text()).toContain("Impossible de charger l'état du sprint")
    expect(view(wrapper).text()).toContain('Alpha ready')
  })
})
