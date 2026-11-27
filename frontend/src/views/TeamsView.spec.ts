import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'

/**
 * TASK 082: écran « Équipes » (/teams) — gestion des équipes et des appartenances.
 *
 * API used by the screen (see tests/Functional/TeamManagement/TeamManagementScreenApiTest.php):
 * - GET    /api/teams/management -> every team (active and archived) ordered by name:
 *          {id, name, archived, actions: {archive, reactivate, delete}} (delete = no sprint and
 *          no task, TASK 127); the screen reloads it
 *          after each team change (mutation responses are the plain {id, name, archived} JSON).
 * - POST   /api/teams {name} -> 201; PATCH /api/teams/{id} {name} -> 200; 422 = violations list.
 * - POST   /api/teams/{id}/archive, POST /api/teams/{id}/reactivate -> 200; archive 409 {"error"}.
 * - DELETE /api/teams/{id} -> 204, 409 {"error"} (team with sprints, or referenced by tasks).
 * - GET    /api/teams/{id}/members -> members {id, email, name, avatar, active};
 *   GET    /api/developers/assignable -> active developers (candidates, current members excluded
 *          by the screen); PUT /api/teams/{id}/members/{devId} -> 200 member list;
 *          DELETE /api/teams/{id}/members/{devId} -> 204.
 *
 * DOM contract (inside data-testid="view-teams"):
 * - create form: input `team-create-name`, button `team-create-submit`;
 * - one `team-row` per team (active teams by name, then archived teams by name) with attribute data-team-id; inside: `team-name`, a `team-archived`
 *   marker only for archived teams, and buttons `team-rename`, `team-archive` (only when
 *   actions.archive), `team-reactivate` (only when actions.reactivate), `team-delete` (only when
 *   actions.delete), `team-open` (opens the team sheet; a click elsewhere on the row, outside its
 *   action buttons, opens it too). `team-archive` and `team-delete` open a
 *   confirmation (`confirm-dialog`, TASK 155): the request leaves on `confirm-dialog-confirm`;
 *   DELETE sends {"confirmed": true}. Reactivation has no confirmation step.
 * - rename: `team-rename` shows, in the row, input `team-rename-input` (prefilled) and button
 *   `team-rename-submit`;
 * - business errors: an element `teams-error` (role="alert") containing the API "error" message;
 * - team sheet `team-detail`: `team-detail-name`, one `team-member` per member (data-developer-id)
 *   with a `team-member-remove` button; a `<select>` `team-member-candidates` (option value =
 *   developer id) and a button `team-member-add` (disabled while no developer is chosen). The first
 *   team of the list is selected by default (and again when the open team disappears).
 */

interface Team {
  id: number
  name: string
  archived: boolean
  hadSprint: boolean
  hasTasks: boolean
}

interface Dev {
  id: number
  email: string
  name: string
  avatar: string | null
  active: boolean
}

interface Call {
  method: string
  url: string
  body: unknown
}

const ALICE: Dev = { id: 1, email: 'alice@example.com', name: 'Alice', avatar: null, active: true }
const BOB: Dev = { id: 2, email: 'bob@example.com', name: 'Bob', avatar: null, active: true }
const CAROL: Dev = { id: 3, email: 'carol@example.com', name: 'Carol', avatar: null, active: true }

const HAS_SPRINTS_ERROR = 'Team "Alpha" has sprints: archive it instead.'
const HAS_TASKS_ERROR = 'Team "Delta" is referenced by tasks and cannot be deleted.'

function response(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function installBackend(initial: Team[], members: Record<number, number[]> = {}) {
  const teams = initial.map((team) => ({ ...team }))
  const memberships: Record<number, number[]> = Object.fromEntries(
    teams.map((team) => [team.id, [...(members[team.id] ?? [])]]),
  )
  const developers = [ALICE, BOB, CAROL]
  const calls: Call[] = []
  let nextId = 100

  const teamJson = (team: Team) => ({ id: team.id, name: team.name, archived: team.archived })
  const membersJson = (teamId: number) =>
    developers.filter((developer) => memberships[teamId].includes(developer.id))

  function answer(method: string, url: string, body: unknown): Response {
    const path = url.split('?')[0]
    let match: RegExpMatchArray | null

    if (path === '/api/health') return response(200, { status: 'ok', database: 'ok' })
    if (path === '/api/me') return response(200, { id: 1, email: ALICE.email, name: 'Alice', avatar: null })
    if (path === '/api/me/preferences') return response(200, { selectedTeamId: null })

    if (path === '/api/teams/management' && method === 'GET') {
      const sorted = [...teams].sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id)
      return response(
        200,
        sorted.map((team) => ({
          ...teamJson(team),
          actions: {
            archive: (team.hadSprint || team.hasTasks) && !team.archived,
            reactivate: team.archived,
            delete: !team.hadSprint && !team.hasTasks,
          },
        })),
      )
    }
    if (path === '/api/teams' && method === 'GET') {
      return response(200, teams.filter((team) => !team.archived).map(teamJson))
    }
    if (path === '/api/teams' && method === 'POST') {
      const name = String((body as { name?: string }).name ?? '').trim()
      if (name === '') return response(422, [{ propertyPath: 'name', message: 'This value should not be blank.' }])
      const team: Team = { id: nextId++, name, archived: false, hadSprint: false, hasTasks: false }
      teams.push(team)
      memberships[team.id] = []
      return response(201, teamJson(team))
    }
    if (path === '/api/developers/assignable' && method === 'GET') {
      return response(200, developers.filter((developer) => developer.active))
    }

    if ((match = path.match(/^\/api\/teams\/(\d+)\/members$/)) && method === 'GET') {
      return response(200, membersJson(Number(match[1])))
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)\/members\/(\d+)$/))) {
      const teamId = Number(match[1])
      const developerId = Number(match[2])
      if (method === 'PUT') {
        if (!memberships[teamId].includes(developerId)) memberships[teamId].push(developerId)
        return response(200, membersJson(teamId))
      }
      if (method === 'DELETE') {
        memberships[teamId] = memberships[teamId].filter((id) => id !== developerId)
        return response(204)
      }
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)\/(archive|reactivate)$/)) && method === 'POST') {
      const team = teams.find((candidate) => candidate.id === Number(match![1]))!
      if (match[2] === 'archive') {
        if (!team.hadSprint && !team.hasTasks) return response(409, { error: `Team "${team.name}" has neither a sprint nor a task and cannot be archived: delete it instead.` })
        team.archived = true
      } else {
        team.archived = false
      }
      return response(200, teamJson(team))
    }
    if ((match = path.match(/^\/api\/teams\/(\d+)$/))) {
      const team = teams.find((candidate) => candidate.id === Number(match![1]))
      if (!team) return response(404, { error: 'Team not found.' })
      if (method === 'PATCH') {
        const name = String((body as { name?: string }).name ?? '').trim()
        if (name === '') return response(422, [{ propertyPath: 'name', message: 'This value should not be blank.' }])
        team.name = name
        return response(200, teamJson(team))
      }
      if (method === 'DELETE') {
        if (team.hadSprint) return response(409, { error: HAS_SPRINTS_ERROR })
        if (team.hasTasks) return response(409, { error: HAS_TASKS_ERROR })
        teams.splice(teams.indexOf(team), 1)
        return response(204)
      }
      if (method === 'GET') return response(200, teamJson(team))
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
      return answer(method, url, body)
    }),
  )

  return { teams, memberships, calls }
}

const ALPHA: Team = { id: 1, name: 'Alpha', archived: false, hadSprint: true, hasTasks: true }
const BRAVO: Team = { id: 2, name: 'Bravo', archived: true, hadSprint: true, hasTasks: true }
const CHARLIE: Team = { id: 3, name: 'Charlie', archived: false, hadSprint: false, hasTasks: false }
const DELTA: Team = { id: 4, name: 'Delta', archived: false, hadSprint: false, hasTasks: true }

async function openTeams(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/teams')
  await flushPromises()
  return wrapper
}

function row(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return (wrapper.get(`[data-testid="team-row"][data-team-id="${id}"]`)) as DOMWrapper<Element>
}

function rowNames(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid="team-row"]').map((item) => item.get('[data-testid="team-name"]').text())
}

async function click(target: Omit<DOMWrapper<Element>, 'exists'>): Promise<void> {
  await target.trigger('click')
  await flushPromises()
}

function sent(calls: Call[], method: string, url: string): Call[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === url)
}

describe('écran Équipes (TASK 082)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  describe('liste des équipes', () => {
    it('lists the active teams in alphabetical order, then the archived ones, and marks the archived ones', async () => {
      installBackend([CHARLIE, BRAVO, ALPHA, { id: 9, name: 'avant-garde', archived: true, hadSprint: false, hasTasks: false }])

      const wrapper = await openTeams()

      expect(rowNames(wrapper)).toEqual(['Alpha', 'Charlie', 'avant-garde', 'Bravo'])
      expect(row(wrapper, BRAVO.id).find('[data-testid="team-archived"]').exists()).toBe(true)
      expect(row(wrapper, ALPHA.id).find('[data-testid="team-archived"]').exists()).toBe(false)
      expect(row(wrapper, CHARLIE.id).find('[data-testid="team-archived"]').exists()).toBe(false)
    })
  })

  describe('création et renommage', () => {
    it('lets a developer create a team', async () => {
      const { calls, teams } = installBackend([ALPHA])
      const wrapper = await openTeams()

      await wrapper.get('[data-testid="team-create-name"]').setValue('Platform')
      await click(wrapper.get('[data-testid="team-create-submit"]'))

      expect(sent(calls, 'POST', '/api/teams').map((call) => call.body)).toEqual([{ name: 'Platform' }])
      const created = teams.find((team) => team.name === 'Platform')!
      expect(rowNames(wrapper)).toEqual(['Alpha', 'Platform'])
      expect(row(wrapper, created.id).find('[data-testid="team-delete"]').exists()).toBe(true)
      expect(row(wrapper, created.id).find('[data-testid="team-archive"]').exists()).toBe(false)
    })

    it('lets a developer rename a team', async () => {
      const { calls } = installBackend([ALPHA, CHARLIE])
      const wrapper = await openTeams()

      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-rename"]'))
      const input = row(wrapper, CHARLIE.id).get('[data-testid="team-rename-input"]')
      expect((input.element as HTMLInputElement).value).toBe('Charlie')
      await input.setValue('Zulu')
      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-rename-submit"]'))

      expect(sent(calls, 'PATCH', `/api/teams/${CHARLIE.id}`).map((call) => call.body)).toEqual([{ name: 'Zulu' }])
      expect(row(wrapper, CHARLIE.id).get('[data-testid="team-name"]').text()).toBe('Zulu')
    })

    it('lets a developer rename an archived team', async () => {
      const { calls } = installBackend([BRAVO])
      const wrapper = await openTeams()

      await click(row(wrapper, BRAVO.id).get('[data-testid="team-rename"]'))
      await row(wrapper, BRAVO.id).get('[data-testid="team-rename-input"]').setValue('Bravo old')
      await click(row(wrapper, BRAVO.id).get('[data-testid="team-rename-submit"]'))

      expect(sent(calls, 'PATCH', `/api/teams/${BRAVO.id}`)).toHaveLength(1)
      expect(row(wrapper, BRAVO.id).get('[data-testid="team-name"]').text()).toBe('Bravo old')
      expect(row(wrapper, BRAVO.id).find('[data-testid="team-archived"]').exists()).toBe(true)
    })
  })

  describe('archivage, réactivation et suppression', () => {
    it('offers archiving only to teams that had a sprint, deletion only to teams that never had one', async () => {
      installBackend([ALPHA, BRAVO, CHARLIE])
      const wrapper = await openTeams()

      const alpha = row(wrapper, ALPHA.id)
      expect(alpha.find('[data-testid="team-archive"]').exists()).toBe(true)
      expect(alpha.find('[data-testid="team-delete"]').exists()).toBe(false)
      expect(alpha.find('[data-testid="team-reactivate"]').exists()).toBe(false)

      const charlie = row(wrapper, CHARLIE.id)
      expect(charlie.find('[data-testid="team-archive"]').exists()).toBe(false)
      expect(charlie.find('[data-testid="team-delete"]').exists()).toBe(true)
      expect(charlie.find('[data-testid="team-reactivate"]').exists()).toBe(false)

      const bravo = row(wrapper, BRAVO.id)
      expect(bravo.find('[data-testid="team-archive"]').exists()).toBe(false)
      expect(bravo.find('[data-testid="team-delete"]').exists()).toBe(false)
      expect(bravo.find('[data-testid="team-reactivate"]').exists()).toBe(true)
    })

    it('archives a team that had a sprint', async () => {
      const { calls } = installBackend([ALPHA])
      const wrapper = await openTeams()

      await click(row(wrapper, ALPHA.id).get('[data-testid="team-archive"]'))
      await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

      expect(sent(calls, 'POST', `/api/teams/${ALPHA.id}/archive`)).toHaveLength(1)
      const alpha = row(wrapper, ALPHA.id)
      expect(alpha.find('[data-testid="team-archived"]').exists()).toBe(true)
      expect(alpha.find('[data-testid="team-archive"]').exists()).toBe(false)
      expect(alpha.find('[data-testid="team-reactivate"]').exists()).toBe(true)
    })

    it('reactivates an archived team', async () => {
      const { calls } = installBackend([BRAVO])
      const wrapper = await openTeams()

      await click(row(wrapper, BRAVO.id).get('[data-testid="team-reactivate"]'))

      expect(sent(calls, 'POST', `/api/teams/${BRAVO.id}/reactivate`)).toHaveLength(1)
      const bravo = row(wrapper, BRAVO.id)
      expect(bravo.find('[data-testid="team-archived"]').exists()).toBe(false)
      expect(bravo.find('[data-testid="team-reactivate"]').exists()).toBe(false)
      expect(bravo.find('[data-testid="team-archive"]').exists()).toBe(true)
    })

    it('deletes a team that never had a sprint', async () => {
      const { calls } = installBackend([ALPHA, CHARLIE])
      const wrapper = await openTeams()

      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-delete"]'))
      await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

      expect(sent(calls, 'DELETE', `/api/teams/${CHARLIE.id}`).map((call) => call.body)).toEqual([{ confirmed: true }])
      expect(rowNames(wrapper)).toEqual(['Alpha'])
      expect(wrapper.find('[data-testid="teams-error"]').exists()).toBe(false)
    })
  })

  describe('erreurs métier', () => {
    it('shows the 409 refusal of a team referenced by tasks and keeps the team', async () => {
      const { teams } = installBackend([{ ...DELTA, hasTasks: false }])
      const wrapper = await openTeams()
      // A task was created meanwhile by someone else: the API now refuses the deletion.
      teams[0].hasTasks = true

      await click(row(wrapper, DELTA.id).get('[data-testid="team-delete"]'))
      await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

      const error = wrapper.get('[data-testid="teams-error"]')
      expect(error.attributes('role')).toBe('alert')
      expect(error.text()).toContain(HAS_TASKS_ERROR)
      expect(rowNames(wrapper)).toEqual(['Delta'])
    })

    it('shows the 409 refusal of a team that has sprints', async () => {
      const { teams } = installBackend([CHARLIE])
      const wrapper = await openTeams()
      // A sprint was started meanwhile by someone else: the API now refuses the deletion.
      teams[0].hadSprint = true

      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-delete"]'))
      await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

      expect(wrapper.get('[data-testid="teams-error"]').text()).toContain(HAS_SPRINTS_ERROR)
      expect(wrapper.findAll('[data-testid="team-row"]')).toHaveLength(1)
    })
  })

  describe("fiche d'équipe et appartenances", () => {
    it('shows the members of a team', async () => {
      installBackend([ALPHA, CHARLIE], { [ALPHA.id]: [ALICE.id, BOB.id] })
      const wrapper = await openTeams()

      await click(row(wrapper, ALPHA.id).get('[data-testid="team-open"]'))

      const detail = wrapper.get('[data-testid="team-detail"]')
      expect(detail.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')
      expect(detail.findAll('[data-testid="team-member"]').map((member) => member.attributes('data-developer-id'))).toEqual([
        String(ALICE.id),
        String(BOB.id),
      ])
      expect(detail.text()).toContain('Alice')
      expect(detail.text()).toContain('Bob')
    })

    it('selects the first team of the list by default, active teams first', async () => {
      installBackend([CHARLIE, BRAVO, ALPHA], { [ALPHA.id]: [ALICE.id] })
      const wrapper = await openTeams()

      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')
      expect(row(wrapper, ALPHA.id).classes()).toContain('team-row--open')
      expect(
        wrapper.findAll('[data-testid="team-member"]').map((member) => member.attributes('data-developer-id')),
      ).toEqual([String(ALICE.id)])
      expect(wrapper.find('[data-testid="team-detail-close"]').exists()).toBe(false)
    })

    it('selects the first team again when the open team is deleted', async () => {
      installBackend([ALPHA, CHARLIE])
      const wrapper = await openTeams()
      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-open"]'))
      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Charlie')

      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-delete"]'))
      await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')
    })

    it('keeps the error of a failed action when the default selection follows it', async () => {
      const { teams } = installBackend([ALPHA, CHARLIE, DELTA])
      const wrapper = await openTeams()
      await click(row(wrapper, DELTA.id).get('[data-testid="team-open"]'))
      // Meanwhile, someone else deleted Delta and started a sprint in Charlie.
      teams.splice(teams.findIndex((team) => team.id === DELTA.id), 1)
      teams.find((team) => team.id === CHARLIE.id)!.hadSprint = true

      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-delete"]'))
      await click(wrapper.get('[data-testid="confirm-dialog-confirm"]'))

      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')
      expect(wrapper.get('[data-testid="teams-error"]').text()).toContain(HAS_SPRINTS_ERROR)
    })

    it('shows no sheet when there is no team', async () => {
      installBackend([])
      const wrapper = await openTeams()

      expect(wrapper.find('[data-testid="team-detail"]').exists()).toBe(false)
    })

    it('counts the members and keeps « Ajouter » disabled without a choice', async () => {
      const { calls } = installBackend([ALPHA], { [ALPHA.id]: [ALICE.id, BOB.id] })
      const wrapper = await openTeams()

      const detail = wrapper.get('[data-testid="team-detail"]')
      expect(detail.text()).toContain('2 membres')
      expect(row(wrapper, ALPHA.id).get('[data-testid="team-open"]').attributes('aria-pressed')).toBe('true')
      expect(detail.get('[data-testid="team-member-add"]').attributes('disabled')).toBeDefined()
      await click(detail.get('[data-testid="team-member-add"]'))
      expect(calls.filter((call) => call.method === 'PUT')).toHaveLength(0)
    })

    it('shows « Retirer » as an icon button named for assistive technologies', async () => {
      installBackend([ALPHA], { [ALPHA.id]: [ALICE.id] })
      const wrapper = await openTeams()

      const remove = wrapper.get(`[data-testid="team-member"][data-developer-id="${ALICE.id}"] [data-testid="team-member-remove"]`)
      expect(remove.find('svg').exists()).toBe(true)
      expect(remove.get('.visually-hidden').text()).toBe('Retirer')
      expect(remove.attributes('title')).toBe(`Retirer ${ALICE.name} de l'équipe`)
    })

    it('opens the team sheet on a click on the row, but not on its action buttons', async () => {
      installBackend([ALPHA, CHARLIE], { [ALPHA.id]: [ALICE.id], [CHARLIE.id]: [BOB.id] })
      const wrapper = await openTeams()
      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')

      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-rename"]'))
      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')

      await click(row(wrapper, CHARLIE.id))
      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Charlie')
      expect(row(wrapper, CHARLIE.id).classes()).toContain('team-row--open')
      expect(
        wrapper.findAll('[data-testid="team-member"]').map((member) => member.attributes('data-developer-id')),
      ).toEqual([String(BOB.id)])
    })

    it('shows a loading state, never the previous team, while the members of another team load', async () => {
      installBackend([ALPHA, CHARLIE], { [ALPHA.id]: [ALICE.id], [CHARLIE.id]: [BOB.id] })
      const wrapper = await openTeams()
      await click(row(wrapper, ALPHA.id).get('[data-testid="team-open"]'))
      expect(wrapper.findAll('[data-testid="team-member"]').map((m) => m.attributes('data-developer-id'))).toEqual([String(ALICE.id)])

      // Click without waiting for the answers: the sheet of Charlie must not show Alpha's members.
      await row(wrapper, CHARLIE.id).get('[data-testid="team-open"]').trigger('click')
      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Charlie')
      expect(wrapper.find('[data-testid="team-detail-loading"]').exists()).toBe(true)
      expect(wrapper.findAll('[data-testid="team-member"]')).toHaveLength(0)
      expect(wrapper.get('[data-testid="team-detail"]').text()).not.toContain('Aucun membre')

      await flushPromises()
      expect(wrapper.find('[data-testid="team-detail-loading"]').exists()).toBe(false)
      expect(wrapper.findAll('[data-testid="team-member"]').map((m) => m.attributes('data-developer-id'))).toEqual([String(BOB.id)])
    })

    it('keeps the members of the last chosen team when an earlier answer arrives late', async () => {
      installBackend([ALPHA, CHARLIE], { [ALPHA.id]: [ALICE.id], [CHARLIE.id]: [BOB.id] })
      const wrapper = await openTeams()
      const realFetch = globalThis.fetch
      let releaseAlpha: () => void = () => {}
      const alphaHeld = new Promise<void>((resolve) => {
        releaseAlpha = resolve
      })
      vi.stubGlobal('fetch', async (input: RequestInfo | URL, init?: RequestInit) => {
        if (String(input).includes(`/api/teams/${ALPHA.id}/members`)) {
          await alphaHeld
        }
        return realFetch(input, init)
      })

      await row(wrapper, ALPHA.id).get('[data-testid="team-open"]').trigger('click')
      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-open"]'))
      releaseAlpha()
      await flushPromises()

      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Charlie')
      expect(wrapper.findAll('[data-testid="team-member"]').map((m) => m.attributes('data-developer-id'))).toEqual([String(BOB.id)])
    })

    it('does not select the row under the backdrop of an open confirmation prompt', async () => {
      installBackend([ALPHA, CHARLIE])
      const wrapper = await openTeams()

      await click(row(wrapper, ALPHA.id).get('[data-testid="team-archive"]'))
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)

      await click(row(wrapper, CHARLIE.id))
      // The backdrop also covers the team names, which are buttons.
      await click(row(wrapper, CHARLIE.id).get('[data-testid="team-open"]'))

      // Alpha, selected by default, stays selected.
      expect(wrapper.get('[data-testid="team-detail-name"]').text()).toContain('Alpha')
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)
    })

    it('says the members could not be loaded instead of showing an empty team', async () => {
      installBackend([ALPHA], { [ALPHA.id]: [ALICE.id] })
      const wrapper = await openTeams()
      const realFetch = globalThis.fetch
      vi.stubGlobal('fetch', async (input: RequestInfo | URL, init?: RequestInit) =>
        String(input).includes(`/api/teams/${ALPHA.id}/members`)
          ? new Response(JSON.stringify({ error: 'Service indisponible.' }), { status: 500, headers: { 'Content-Type': 'application/json' } })
          : realFetch(input, init),
      )

      await click(row(wrapper, ALPHA.id).get('[data-testid="team-open"]'))

      const detail = wrapper.get('[data-testid="team-detail"]')
      expect(detail.find('[data-testid="team-detail-failed"]').exists()).toBe(true)
      expect(detail.text()).not.toContain('Aucun membre')
      expect(detail.text()).not.toContain('Tous les développeurs sont membres')
      expect(detail.get('[data-testid="team-member-candidates"]').attributes('disabled')).toBeDefined()
      expect(wrapper.find('[data-testid="teams-error"]').exists()).toBe(true)
    })

    it('adds a developer to a team the current developer does not belong to', async () => {
      const { calls, memberships } = installBackend([ALPHA], { [ALPHA.id]: [BOB.id] })
      const wrapper = await openTeams()
      await click(row(wrapper, ALPHA.id).get('[data-testid="team-open"]'))

      const select = wrapper.get('[data-testid="team-member-candidates"]')
      const candidates = select.findAll('option').map((option) => option.attributes('value')).filter((value) => value)
      expect(candidates).toContain(String(CAROL.id))
      expect(candidates).not.toContain(String(BOB.id))

      await select.setValue(String(CAROL.id))
      await click(wrapper.get('[data-testid="team-member-add"]'))

      expect(sent(calls, 'PUT', `/api/teams/${ALPHA.id}/members/${CAROL.id}`)).toHaveLength(1)
      expect(memberships[ALPHA.id]).toContain(CAROL.id)
      expect(
        wrapper.findAll('[data-testid="team-member"]').map((member) => member.attributes('data-developer-id')),
      ).toEqual([String(BOB.id), String(CAROL.id)])
    })

    it('removes a developer from a team', async () => {
      const { calls, memberships } = installBackend([ALPHA], { [ALPHA.id]: [ALICE.id, BOB.id] })
      const wrapper = await openTeams()
      await click(row(wrapper, ALPHA.id).get('[data-testid="team-open"]'))

      const bob = wrapper.get(`[data-testid="team-member"][data-developer-id="${BOB.id}"]`)
      await click(bob.get('[data-testid="team-member-remove"]'))

      expect(sent(calls, 'DELETE', `/api/teams/${ALPHA.id}/members/${BOB.id}`)).toHaveLength(1)
      expect(memberships[ALPHA.id]).toEqual([ALICE.id])
      expect(
        wrapper.findAll('[data-testid="team-member"]').map((member) => member.attributes('data-developer-id')),
      ).toEqual([String(ALICE.id)])
      const candidates = wrapper
        .get('[data-testid="team-member-candidates"]')
        .findAll('option')
        .map((option) => option.attributes('value'))
      expect(candidates).toContain(String(BOB.id))
    })

    it('manages the members of an archived team', async () => {
      const { calls } = installBackend([BRAVO])
      const wrapper = await openTeams()
      await click(row(wrapper, BRAVO.id).get('[data-testid="team-open"]'))

      await wrapper.get('[data-testid="team-member-candidates"]').setValue(String(ALICE.id))
      await click(wrapper.get('[data-testid="team-member-add"]'))

      expect(sent(calls, 'PUT', `/api/teams/${BRAVO.id}/members/${ALICE.id}`)).toHaveLength(1)
      expect(wrapper.findAll('[data-testid="team-member"]')).toHaveLength(1)
    })
  })
})
