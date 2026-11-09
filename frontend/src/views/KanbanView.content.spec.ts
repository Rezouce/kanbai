import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA, BETA } from '../testing/fakeAccountBackend'
import { installKanbanBackend, kanbanItem } from '../testing/fakeKanbanBackend'

/**
 * TASK 096, functional test of the content: the whole SPA (App.vue + router) opened on /kanban,
 * on top of fakeAccountBackend (session, selected team, team switcher) and fakeKanbanBackend
 * (GET /api/teams/{id}/kanban). DOM contract: see KanbanView.spec.ts (kanban-column with
 * data-status, kanban-card with data-task-id and kanban-card-title, kanban-sprint,
 * kanban-no-sprint).
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }
const BETA_SPRINT = { id: 13, number: 1, name: 'Sprint Beta 1', startedAt: '2026-10-21T08:00:00.000+00:00' }

function setup(selectedTeamId: number | null = ALPHA.id, betaSprint: typeof BETA_SPRINT | null = BETA_SPRINT) {
  const account = installAccountBackend({ selectedTeamId, teams: [ALPHA, BETA] })
  const kanban = installKanbanBackend({
    boards: {
      [ALPHA.id]: {
        team: ALPHA,
        sprint: SPRINT,
        items: [
          kanbanItem(10, { title: 'Second in backlog', team: ALPHA, status: 'todo', backlogPosition: 4 }),
          kanbanItem(11, { title: 'Top of the backlog', team: ALPHA, status: 'todo', backlogPosition: -1 }),
          kanbanItem(12, { title: 'Being done', team: ALPHA, status: 'in_progress', backlogPosition: 2 }),
          kanbanItem(13, { title: 'Already shipped', team: ALPHA, status: 'done', backlogPosition: 0 }),
          kanbanItem(14, { title: 'Shipped later', team: ALPHA, status: 'done', backlogPosition: 7 }),
        ],
      },
      [BETA.id]: {
        team: BETA,
        sprint: betaSprint,
        items: [kanbanItem(20, { title: 'Beta work', team: BETA, status: 'in_progress', backlogPosition: 0 })],
      },
    },
  })
  return { account, kanban }
}

const mounted: VueWrapper[] = []

async function openKanban(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/kanban')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

function titlesOf(wrapper: VueWrapper, status: string): string[] {
  const column = wrapper
    .findAll('[data-testid="view-kanban"] [data-testid="kanban-column"]')
    .find((c) => c.attributes('data-status') === status)
  expect(column, `column ${status}`).toBeDefined()
  return column!.findAll('[data-testid="kanban-card-title"]').map((title) => title.text().trim())
}

async function switchTeam(wrapper: VueWrapper, teamId: number): Promise<void> {
  await wrapper.get('[data-testid="team-switcher"]').setValue(String(teamId))
  await flushPromises()
}

describe('Kanban screen content (TASK 096)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
  })

  it('shows the tasks of the active sprint of the selected team, Done included, in backlog order', async () => {
    const { kanban } = setup()

    const wrapper = await openKanban()

    expect(kanban.calls.map((call) => call.url.split('?')[0])).toEqual(['/api/teams/1/kanban'])
    expect(wrapper.get('[data-testid="kanban-sprint"]').text()).toContain('Sprint 3')
    expect(titlesOf(wrapper, 'todo')).toEqual(['Top of the backlog', 'Second in backlog'])
    expect(titlesOf(wrapper, 'in_progress')).toEqual(['Being done'])
    expect(titlesOf(wrapper, 'done')).toEqual(['Already shipped', 'Shipped later'])
  })

  it('shows the Kanban of the team chosen in the header switcher', async () => {
    const { kanban } = setup()
    const wrapper = await openKanban()

    await switchTeam(wrapper, BETA.id)

    expect(kanban.calls.map((call) => call.url.split('?')[0])).toEqual(['/api/teams/1/kanban', '/api/teams/2/kanban'])
    expect(wrapper.get('[data-testid="kanban-sprint"]').text()).toContain('Sprint Beta 1')
    expect(titlesOf(wrapper, 'todo')).toEqual([])
    expect(titlesOf(wrapper, 'in_progress')).toEqual(['Beta work'])
    expect(titlesOf(wrapper, 'done')).toEqual([])
  })

  it('says that there is no active sprint for a team without one', async () => {
    setup(BETA.id, null)

    const wrapper = await openKanban()

    expect(wrapper.find('[data-testid="view-kanban"] [data-testid="kanban-no-sprint"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-testid="kanban-card"]')).toHaveLength(0)
  })

  it('requests no Kanban when no team is selected', async () => {
    const { kanban } = setup(null)

    const wrapper = await openKanban()

    expect(wrapper.find('[data-testid="view-kanban"]').exists()).toBe(true)
    expect(kanban.calls).toHaveLength(0)
    expect(wrapper.findAll('[data-testid="kanban-card"]')).toHaveLength(0)
  })
})
