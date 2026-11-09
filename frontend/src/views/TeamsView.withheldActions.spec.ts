import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'

/**
 * TASK 127: the « Équipes » screen never offers an action the API will refuse.
 *
 * GET /api/teams/management computes the actions (see
 * tests/Functional/TeamManagement/TeamManagementActionsConsistencyTest.php):
 *   delete  = the team never had a sprint AND no task references it;
 *   archive = the team has had a sprint and is not archived; reactivate = the team is archived.
 * A team without sprint but with tasks gets every action false.
 *
 * DOM contract (in addition to TeamsView.spec.ts):
 * - `team-delete` / `team-archive` / `team-reactivate` exist only when the matching action is true;
 * - an active team offering neither deletion nor archiving shows, in its row, an element
 *   `team-no-action` with an explanatory text (it mentions the tasks and the sprint); no other
 *   row shows it.
 */

interface ManagedTeamJson {
  id: number
  name: string
  archived: boolean
  actions: { archive: boolean; reactivate: boolean; delete: boolean }
}

interface Call {
  method: string
  url: string
}

function response(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

const FRESH: ManagedTeamJson = { id: 1, name: 'Alpha', archived: false, actions: { archive: false, reactivate: false, delete: true } }
const WITH_TASKS: ManagedTeamJson = { id: 2, name: 'Bravo', archived: false, actions: { archive: false, reactivate: false, delete: false } }
const WITH_SPRINT: ManagedTeamJson = { id: 3, name: 'Charlie', archived: false, actions: { archive: true, reactivate: false, delete: false } }
const ARCHIVED: ManagedTeamJson = { id: 4, name: 'Delta', archived: true, actions: { archive: false, reactivate: true, delete: false } }

function installBackend(teams: ManagedTeamJson[]): Call[] {
  const calls: Call[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      calls.push({ method, url })
      const path = url.split('?')[0]
      if (path === '/api/health') return response(200, { status: 'ok', database: 'ok' })
      if (path === '/api/me') return response(200, { id: 1, email: 'alice@example.com', name: 'Alice', avatar: null })
      if (path === '/api/me/preferences') return response(200, { selectedTeamId: null })
      if (path === '/api/teams/management' && method === 'GET') return response(200, teams)
      if (path === '/api/teams' && method === 'GET') {
        return response(200, teams.filter((team) => !team.archived).map(({ id, name, archived }) => ({ id, name, archived })))
      }
      return response(404, { error: 'Not found.' })
    }),
  )
  return calls
}

async function openTeams(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/teams')
  await flushPromises()
  return wrapper
}

function row(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="team-row"][data-team-id="${id}"]`) as DOMWrapper<Element>
}

describe('écran Équipes : actions refusées par l’API (TASK 127)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('does not offer « Supprimer » to a team without sprint but with tasks, nor « Archiver »', async () => {
    const calls = installBackend([WITH_TASKS])
    const wrapper = await openTeams()

    const bravo = row(wrapper, WITH_TASKS.id)
    expect(bravo.find('[data-testid="team-delete"]').exists()).toBe(false)
    expect(bravo.find('[data-testid="team-archive"]').exists()).toBe(false)
    expect(bravo.find('[data-testid="team-reactivate"]').exists()).toBe(false)
    expect(bravo.text()).not.toContain('Supprimer')
    expect(calls.filter((call) => call.method === 'DELETE')).toEqual([])
  })

  it('explains why a team without sprint but with tasks can be neither deleted nor archived', async () => {
    installBackend([WITH_TASKS])
    const wrapper = await openTeams()

    const explanation = row(wrapper, WITH_TASKS.id).get('[data-testid="team-no-action"]')
    expect(explanation.text().trim()).not.toBe('')
    expect(explanation.text()).toMatch(/tâche/i)
    expect(explanation.text()).toMatch(/sprint/i)
  })

  it('shows exactly the actions the API offers, and the explanation only where none applies', async () => {
    installBackend([FRESH, WITH_TASKS, WITH_SPRINT, ARCHIVED])
    const wrapper = await openTeams()

    for (const team of [FRESH, WITH_TASKS, WITH_SPRINT, ARCHIVED]) {
      const teamRow = row(wrapper, team.id)
      expect(teamRow.find('[data-testid="team-delete"]').exists(), `${team.name} delete`).toBe(team.actions.delete)
      expect(teamRow.find('[data-testid="team-archive"]').exists(), `${team.name} archive`).toBe(team.actions.archive)
      expect(teamRow.find('[data-testid="team-reactivate"]').exists(), `${team.name} reactivate`).toBe(team.actions.reactivate)
      expect(teamRow.find('[data-testid="team-no-action"]').exists(), `${team.name} explanation`).toBe(team === WITH_TASKS)
    }
  })
})
