import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory } from 'vue-router'
import { mountApp } from './testing/mountApp'
import { BETA, installAccountBackend, type FakeTeam } from './testing/fakeAccountBackend'
import { installBacklogBackend } from './testing/fakeBacklogBackend'
import { backlogTask } from './testing/fakeTaskCreationBackend'
import { closedSprintSummary, installClosedSprintBackend } from './testing/fakeClosedSprintBackend'
import { createAppRouter } from './router'
import TaskHistory from './components/task/TaskHistory.vue'

/**
 * TASK 150: archived teams can be consulted from the interface.
 *
 * - The shell loads every team with GET /api/teams?includeArchived=true. The switcher
 *   (`team-switcher`) offers the active teams as plain options and the archived ones in an
 *   <optgroup label="Équipes archivées">.
 * - Choosing an archived team stores it (PUT /api/me/selected-team, accepted by the server) and
 *   shows it in the header with the `selected-team-archived` mark (consultation mode).
 * - For an archived team, the backlog (/backlog) and the closed sprints (/sprints/closed) are
 *   listed, but "Nouvelle tâche" (`task-create-open`) and "Démarrer un sprint"
 *   (`sprint-start-open`) are not offered. They are offered again for an active team.
 * - TaskHistory: a closed sprint of the history links to its consultation,
 *   `history-sprint-link-<sprintId>` = <a href="/sprints/<sprintId>/meeting">, so the sprints of an
 *   archived team are reachable without selecting it. A running sprint has no such link.
 */

const GAMMA: FakeTeam = { id: 3, name: 'Équipe Gamma', archived: true }

const mounted: VueWrapper[] = []

function setup(selectedTeamId: number | null) {
  const account = installAccountBackend({ selectedTeamId, teams: [BETA, GAMMA] })
  installBacklogBackend({
    teams: [BETA, GAMMA],
    backlogs: {
      [BETA.id]: [backlogTask(201, BETA, { title: 'Beta task', backlogPosition: 0 })],
      [GAMMA.id]: [
        backlogTask(301, GAMMA, { title: 'Gamma first', backlogPosition: 0 }),
        backlogTask(302, GAMMA, { title: 'Gamma second', backlogPosition: 1 }),
      ],
    },
  })
  installClosedSprintBackend({
    teams: [BETA, GAMMA],
    lists: {
      [BETA.id]: [],
      [GAMMA.id]: [closedSprintSummary(31, { name: 'Gamma sprint 1' })],
    },
  })
  return account
}

async function open(path: string): Promise<VueWrapper> {
  const { wrapper } = await mountApp(path)
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

function backlogTitles(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid="backlog-task-title"]').map((title) => title.text())
}

describe('consultation des équipes archivées (TASK 150)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.unstubAllGlobals()
  })

  it('loads the archived teams and offers them in a separate group of the switcher', async () => {
    const { calls } = setup(BETA.id)

    const wrapper = await open('/backlog')

    expect(calls.some((call) => call.method === 'GET' && call.url.startsWith('/api/teams?') && call.url.includes('includeArchived=true'))).toBe(true)
    const group = wrapper.get('[data-testid="team-switcher"] optgroup[label="Équipes archivées"]')
    expect(group.findAll('option').map((option) => option.text())).toEqual([GAMMA.name])
    expect(wrapper.findAll('[data-testid="team-switcher"] > option').map((option) => option.text())).toEqual(['Aucune équipe', BETA.name])
  })

  it('selects an archived team: its backlog is listed without task creation nor sprint start', async () => {
    const { backend } = setup(BETA.id)
    const wrapper = await open('/backlog')
    expect(wrapper.find('[data-testid="task-create-open"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="sprint-start-open"]').exists()).toBe(true)

    await wrapper.get('[data-testid="team-switcher"]').setValue(String(GAMMA.id))
    await flushPromises()

    expect(backend.selectedTeamId).toBe(GAMMA.id)
    expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(GAMMA.name)
    expect(wrapper.find('[data-testid="selected-team-archived"]').exists()).toBe(true)
    await vi.waitFor(() => expect(backlogTitles(wrapper)).toEqual(['Gamma first', 'Gamma second']))
    expect(wrapper.find('[data-testid="task-create-open"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="sprint-start-open"]').exists()).toBe(false)
  })

  it('offers the creation actions again when switching back to an active team', async () => {
    setup(GAMMA.id)
    const wrapper = await open('/backlog')
    await vi.waitFor(() => expect(backlogTitles(wrapper)).toEqual(['Gamma first', 'Gamma second']))
    expect(wrapper.find('[data-testid="task-create-open"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="sprint-start-open"]').exists()).toBe(false)

    await wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
    await flushPromises()

    await vi.waitFor(() => expect(backlogTitles(wrapper)).toEqual(['Beta task']))
    expect(wrapper.find('[data-testid="task-create-open"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="sprint-start-open"]').exists()).toBe(true)
  })

  it('lists the closed sprints of the selected archived team', async () => {
    setup(GAMMA.id)

    const wrapper = await open('/sprints/closed')

    await vi.waitFor(() => expect(wrapper.find('[data-testid="closed-sprint-row-31"]').exists()).toBe(true))
    expect(wrapper.get('[data-testid="closed-sprint-row-31"]').text()).toContain('Gamma sprint 1')
    expect(wrapper.find('[data-testid="closed-sprints-no-team"]').exists()).toBe(false)
  })
})

describe('historique de tâche : lien vers le sprint clôturé (TASK 150)', () => {
  const entry = (sprintId: number, endedAt: string | null) => ({
    sprint: {
      id: sprintId,
      number: sprintId,
      name: `Sprint ${sprintId}`,
      team: { id: GAMMA.id, name: GAMMA.name, archived: true },
      startedAt: '2026-10-13T08:00:00.000+00:00',
      endedAt,
    },
    occurrence: {
      id: sprintId * 10,
      addedAfterStart: false,
      addedAt: '2026-10-13T08:00:00.000+00:00',
      statusAtStart: 'todo',
      statusAtEnd: endedAt === null ? null : 'done',
      plannedStoryPoints: 3,
      initialTotalStoryPoints: 5,
      expectedStatus: 'done',
      typeAtEntry: { id: 1, name: 'Feature' },
      doneStoryPoints: 3,
      revisedRemainingStoryPoints: 0,
      revisedTotalStoryPoints: 5,
    },
    closingComment: null,
    blockages: [],
  })

  it('links a closed sprint to its consultation, not a running one', async () => {
    const router = createAppRouter(createMemoryHistory())
    await router.push('/tasks/5')
    await router.isReady()

    const wrapper = mount(TaskHistory, {
      props: { history: { archive: null, sprints: [entry(31, '2026-10-27T08:00:00.000+00:00'), entry(32, null)], blockages: [] } as never },
      global: { plugins: [router] },
    })
    mounted.push(wrapper)

    const link = wrapper.get('[data-testid="history-sprint-link-31"]')
    expect(link.element.tagName).toBe('A')
    expect(link.attributes('href')).toBe('/sprints/31/meeting')
    expect(wrapper.find('[data-testid="history-sprint-link-32"]').exists()).toBe(false)
  })
})
