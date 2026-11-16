import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 155: archiving and deleting a team go through a confirmation (ConfirmedAction) that
 * shows the consequences before any API call.
 *
 * - `team-archive` / `team-delete` (same test ids as before) only open a prompt
 *   (`confirm-dialog`, inside the team row) listing the consequences
 *   (`confirm-dialog-consequence`): consequencesOf('archive-team', {teamName}) and
 *   consequencesOf('delete-team', {teamName}).
 *   - archiving: the team is no longer offered to create tasks nor to start a sprint, its data
 *     is kept (and it can be reactivated);
 *   - deletion: definitive.
 * - `confirm-dialog-cancel` closes the prompt without any request.
 * - `confirm-dialog-confirm` sends POST /api/teams/{id}/archive, or DELETE /api/teams/{id} with
 *   the body {"confirmed": true} required by the backend (decision recorded in Kanbai.md §15).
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
  body: unknown
}

const WITH_TASKS: ManagedTeamJson = { id: 1, name: 'Alpha', archived: false, actions: { archive: true, reactivate: false, delete: false } }
const FRESH: ManagedTeamJson = { id: 2, name: 'Bravo', archived: false, actions: { archive: false, reactivate: false, delete: true } }

function response(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function installBackend(initial: ManagedTeamJson[]): Call[] {
  const teams = initial.map((team) => ({ ...team, actions: { ...team.actions } }))
  const calls: Call[] = []

  function answer(method: string, path: string): Response {
    let match: RegExpMatchArray | null
    if (path === '/api/health') return response(200, { status: 'ok', database: 'ok' })
    if (path === '/api/me') return response(200, { id: 1, email: 'alice@example.com', name: 'Alice', avatar: null })
    if (path === '/api/me/preferences') return response(200, { selectedTeamId: null })
    if (path === '/api/teams/management' && method === 'GET') return response(200, structuredClone(teams))
    if (path === '/api/teams' && method === 'GET') {
      return response(200, teams.filter((team) => !team.archived).map(({ id, name, archived }) => ({ id, name, archived })))
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)\/archive$/)) && method === 'POST') {
      const team = teams.find((candidate) => candidate.id === Number(match![1]))!
      team.archived = true
      team.actions = { archive: false, reactivate: true, delete: false }
      return response(200, { id: team.id, name: team.name, archived: true })
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)$/)) && method === 'DELETE') {
      const index = teams.findIndex((candidate) => candidate.id === Number(match![1]))
      teams.splice(index, 1)
      return response(204)
    }
    return response(404, { error: 'Not found.' })
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return answer(method, url.split('?')[0])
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

async function click(target: Omit<DOMWrapper<Element>, 'exists'>): Promise<void> {
  await target.trigger('click')
  await flushPromises()
}

function mutations(calls: Call[]): Call[] {
  return calls.filter((call) => call.method !== 'GET')
}

function shownConsequences(wrapper: VueWrapper): string[] {
  return wrapper.get('[data-testid="confirm-dialog"]').findAll('[data-testid="confirm-dialog-consequence"]').map((item) => item.text())
}

describe('consequences of the team operations (TASK 155)', () => {
  it('announces that an archived team is no longer offered and that its data is kept', () => {
    const text = consequencesOf('archive-team', { teamName: 'Alpha' }).join('\n')

    expect(text).toContain('Alpha')
    expect(text).toMatch(/tâches?/i)
    expect(text).toMatch(/sprint/i)
    expect(text).toMatch(/conserv/i)
  })

  it('announces a team deletion as definitive', () => {
    const text = consequencesOf('delete-team', { teamName: 'Bravo' }).join('\n')

    expect(text).toContain('Bravo')
    expect(text).toMatch(/définitiv/i)
  })
})

describe('écran Équipes : confirmation de l’archivage et de la suppression (TASK 155)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('opens a confirmation listing the consequences when « Archiver » is clicked, without any request', async () => {
    const calls = installBackend([WITH_TASKS])
    const wrapper = await openTeams()

    await click(row(wrapper, WITH_TASKS.id).get('[data-testid="team-archive"]'))

    expect(row(wrapper, WITH_TASKS.id).find('[data-testid="confirm-dialog"]').exists()).toBe(true)
    expect(shownConsequences(wrapper)).toEqual(consequencesOf('archive-team', { teamName: 'Alpha' }))
    expect(mutations(calls)).toEqual([])
  })

  it('opens a confirmation listing the consequences when « Supprimer » is clicked, without any request', async () => {
    const calls = installBackend([FRESH])
    const wrapper = await openTeams()

    await click(row(wrapper, FRESH.id).get('[data-testid="team-delete"]'))

    expect(row(wrapper, FRESH.id).find('[data-testid="confirm-dialog"]').exists()).toBe(true)
    expect(shownConsequences(wrapper)).toEqual(consequencesOf('delete-team', { teamName: 'Bravo' }))
    expect(mutations(calls)).toEqual([])
  })

  it.each([
    ['team-archive', WITH_TASKS],
    ['team-delete', FRESH],
  ] as const)('« Annuler » after %s sends no request and keeps the team', async (testId, team) => {
    const calls = installBackend([team])
    const wrapper = await openTeams()

    await click(row(wrapper, team.id).get(`[data-testid="${testId}"]`))
    await click(wrapper.get('[data-testid="confirm-dialog-cancel"]'))

    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(mutations(calls)).toEqual([])
    expect(row(wrapper, team.id).find('[data-testid="team-archived"]').exists()).toBe(false)
  })

  it('archives the team once confirmed', async () => {
    const calls = installBackend([WITH_TASKS])
    const wrapper = await openTeams()

    await click(row(wrapper, WITH_TASKS.id).get('[data-testid="team-archive"]'))
    await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

    expect(mutations(calls).map((call) => [call.method, call.url])).toEqual([['POST', `/api/teams/${WITH_TASKS.id}/archive`]])
    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(row(wrapper, WITH_TASKS.id).find('[data-testid="team-archived"]').exists()).toBe(true)
  })

  it('deletes the team once confirmed, sending the confirmation flag', async () => {
    const calls = installBackend([WITH_TASKS, FRESH])
    const wrapper = await openTeams()

    await click(row(wrapper, FRESH.id).get('[data-testid="team-delete"]'))
    await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

    expect(mutations(calls)).toEqual([{ method: 'DELETE', url: `/api/teams/${FRESH.id}`, body: { confirmed: true } }])
    expect(wrapper.find(`[data-testid="team-row"][data-team-id="${FRESH.id}"]`).exists()).toBe(false)
  })
})
