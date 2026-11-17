import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'

/**
 * TASK 189 (point 2): the team selector of the header (App.vue, `team-switcher`) follows the
 * changes made in the « Équipes » screen (/teams), without reloading the page.
 *
 * The header lists the teams of GET /api/teams?includeArchived=true: active teams as plain
 * options, archived ones in the optgroup « Équipes archivées ». After a creation, a renaming, an
 * archiving, a reactivation, a deletion of a team, or a change of members, the header reloads that
 * list (a member change does not change the list itself, but the header must re-read it).
 */

interface Team {
  id: number
  name: string
  archived: boolean
  hadSprint: boolean
}

interface Call {
  method: string
  url: string
  body: unknown
}

const ALICE = { id: 1, email: 'alice@example.com', name: 'Alice', avatar: null, active: true }
const BOB = { id: 2, email: 'bob@example.com', name: 'Bob', avatar: null, active: true }

function response(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function installBackend(initial: Team[]) {
  const teams = initial.map((team) => ({ ...team }))
  const memberships: Record<number, number[]> = Object.fromEntries(teams.map((team) => [team.id, [] as number[]]))
  const calls: Call[] = []
  let nextId = 100

  const teamJson = (team: Team) => ({ id: team.id, name: team.name, archived: team.archived })
  const byName = (a: Team, b: Team) => a.name.localeCompare(b.name) || a.id - b.id
  const members = (teamId: number) => [ALICE, BOB].filter((developer) => memberships[teamId].includes(developer.id))

  function answer(method: string, url: string, body: unknown): Response {
    const [path, query = ''] = url.split('?')
    let match: RegExpMatchArray | null

    if (path === '/api/health') return response(200, { status: 'ok', database: 'ok' })
    if (path === '/api/me') return response(200, { id: ALICE.id, email: ALICE.email, name: ALICE.name, avatar: null })
    if (path === '/api/me/preferences') return response(200, { selectedTeamId: null })
    if (path === '/api/teams/management' && method === 'GET') {
      return response(
        200,
        [...teams].sort(byName).map((team) => ({
          ...teamJson(team),
          actions: { archive: team.hadSprint && !team.archived, reactivate: team.archived, delete: !team.hadSprint },
        })),
      )
    }
    if (path === '/api/teams' && method === 'GET') {
      const includeArchived = new URLSearchParams(query).get('includeArchived') === 'true'
      return response(200, [...teams].sort(byName).filter((team) => includeArchived || !team.archived).map(teamJson))
    }
    if (path === '/api/teams' && method === 'POST') {
      const team: Team = { id: nextId++, name: String((body as { name: string }).name).trim(), archived: false, hadSprint: false }
      teams.push(team)
      memberships[team.id] = []
      return response(201, teamJson(team))
    }
    if (path === '/api/developers/assignable' && method === 'GET') return response(200, [ALICE, BOB])
    if ((match = path.match(/^\/api\/teams\/(\d+)\/members$/)) && method === 'GET') return response(200, members(Number(match[1])))
    if ((match = path.match(/^\/api\/teams\/(\d+)\/members\/(\d+)$/))) {
      const teamId = Number(match[1])
      const developerId = Number(match[2])
      if (method === 'PUT') {
        memberships[teamId].push(developerId)
        return response(200, members(teamId))
      }
      if (method === 'DELETE') {
        memberships[teamId] = memberships[teamId].filter((id) => id !== developerId)
        return response(204)
      }
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)\/(archive|reactivate)$/)) && method === 'POST') {
      const team = teams.find((candidate) => candidate.id === Number(match![1]))!
      team.archived = match[2] === 'archive'
      return response(200, teamJson(team))
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)$/))) {
      const team = teams.find((candidate) => candidate.id === Number(match![1]))!
      if (method === 'PATCH') {
        team.name = String((body as { name: string }).name).trim()
        return response(200, teamJson(team))
      }
      if (method === 'DELETE') {
        teams.splice(teams.indexOf(team), 1)
        return response(204)
      }
    }

    return response(404, { error: 'Not found.' })
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return answer(method, url, body)
    }),
  )

  return { calls }
}

const ALPHA: Team = { id: 1, name: 'Alpha', archived: false, hadSprint: true }
const BRAVO: Team = { id: 2, name: 'Bravo', archived: true, hadSprint: true }
const CHARLIE: Team = { id: 3, name: 'Charlie', archived: false, hadSprint: false }

const mounted: VueWrapper[] = []

async function openTeams(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/teams')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

async function click(target: Omit<DOMWrapper<Element>, 'exists'>): Promise<void> {
  await target.trigger('click')
  await flushPromises()
}

function row(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="team-row"][data-team-id="${id}"]`) as DOMWrapper<Element>
}

/** Active teams offered by the header selector (outside the archived optgroup). */
function activeOptions(wrapper: VueWrapper): string[] {
  return wrapper
    .get('[data-testid="team-switcher"]')
    .findAll(':scope > option')
    .filter((option) => option.attributes('value') !== '')
    .map((option) => option.text().trim())
}

/** Archived teams offered by the header selector. */
function archivedOptions(wrapper: VueWrapper): string[] {
  return wrapper
    .get('[data-testid="team-switcher"]')
    .findAll('optgroup option')
    .map((option) => option.text().trim())
}

function headerTeamLoads(calls: Call[]): number {
  return calls.filter((call) => call.method === 'GET' && call.url === '/api/teams?includeArchived=true').length
}

describe('header team selector follows the « Équipes » screen (TASK 189)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
  })

  it('offers a created team without reloading the page, and it can be selected', async () => {
    installBackend([ALPHA])
    const wrapper = await openTeams()
    expect(activeOptions(wrapper)).toEqual(['Alpha'])

    await wrapper.get('[data-testid="team-create-name"]').setValue('Platform')
    await click(wrapper.get('[data-testid="team-create-submit"]'))

    expect(activeOptions(wrapper)).toEqual(['Alpha', 'Platform'])
    const created = wrapper
      .get('[data-testid="team-switcher"]')
      .findAll('option')
      .find((option) => option.text().trim() === 'Platform')!
    expect(created.attributes('value')).toBe('100')
  })

  it('shows the new name of a renamed team', async () => {
    installBackend([ALPHA, CHARLIE])
    const wrapper = await openTeams()

    await click(row(wrapper, CHARLIE.id).get('[data-testid="team-rename"]'))
    await row(wrapper, CHARLIE.id).get('[data-testid="team-rename-input"]').setValue('Delta')
    await click(row(wrapper, CHARLIE.id).get('[data-testid="team-rename-submit"]'))

    expect(activeOptions(wrapper)).toEqual(['Alpha', 'Delta'])
  })

  it('moves an archived team to the archived group, and back when reactivated', async () => {
    installBackend([ALPHA, BRAVO, CHARLIE])
    const wrapper = await openTeams()
    expect(archivedOptions(wrapper)).toEqual(['Bravo'])

    await click(row(wrapper, ALPHA.id).get('[data-testid="team-archive"]'))
    await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

    expect(activeOptions(wrapper)).toEqual(['Charlie'])
    expect(archivedOptions(wrapper)).toEqual(['Alpha', 'Bravo'])

    await click(row(wrapper, BRAVO.id).get('[data-testid="team-reactivate"]'))

    expect(activeOptions(wrapper)).toEqual(['Bravo', 'Charlie'])
    expect(archivedOptions(wrapper)).toEqual(['Alpha'])
  })

  it('no longer offers a deleted team', async () => {
    installBackend([ALPHA, CHARLIE])
    const wrapper = await openTeams()

    await click(row(wrapper, CHARLIE.id).get('[data-testid="team-delete"]'))
    await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

    expect(activeOptions(wrapper)).toEqual(['Alpha'])
  })

  it('reloads the header teams after a change of members', async () => {
    const { calls } = installBackend([ALPHA])
    const wrapper = await openTeams()
    await click(row(wrapper, ALPHA.id).get('[data-testid="team-open"]'))

    const before = headerTeamLoads(calls)
    await wrapper.get('[data-testid="team-member-candidates"]').setValue(String(BOB.id))
    await click(wrapper.get('[data-testid="team-member-add"]'))
    expect(headerTeamLoads(calls)).toBeGreaterThan(before)

    const afterAdd = headerTeamLoads(calls)
    const bob = wrapper.findAll('[data-testid="team-member"]').find((member) => member.attributes('data-developer-id') === String(BOB.id))!
    await click(bob.get('[data-testid="team-member-remove"]'))
    const confirm = wrapper.find('[data-testid="confirm-dialog-confirm"]')
    if (confirm.exists()) await click(confirm)
    expect(headerTeamLoads(calls)).toBeGreaterThan(afterAdd)
  })
})
