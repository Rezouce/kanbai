import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { mountApp } from './testing/mountApp'

/**
 * TASK 069: navigation principale (desktop).
 *
 * The SPA is mounted the way the browser mounts it (App.vue + the router of TASK 079), against a fake
 * backend that answers the real API routes:
 * - GET /api/me: 200 for an active developer, 401 otherwise (deactivated or anonymous);
 * - GET /api/me/preferences: 200 {"selectedTeamId": int|null}, the team kept across logins;
 * - PUT /api/me/selected-team: 204, body {"teamId": int|null}, stored on the server;
 * - GET /api/teams: the active teams; with includeArchived=true (TASK 150), every team.
 *
 * Contract used by these tests (data-testid): nav-backlog, nav-kanban, nav-closed-sprints,
 * nav-teams, nav-projects, nav-task-types, nav-account (navigation items, <a> or <button>, with
 * aria-current="page" on the active one), section-title (heading of the displayed section),
 * team-switcher (a <select> of teams), selected-team (the selected team's name).
 */

const SECTIONS = [
  { key: 'backlog', label: 'Backlog' },
  { key: 'kanban', label: 'Kanban' },
  { key: 'closed-sprints', label: 'Sprints clôturés' },
  { key: 'teams', label: 'Équipes' },
  { key: 'projects', label: 'Projets' },
  { key: 'task-types', label: 'Types' },
  { key: 'account', label: 'Paramètres du compte' },
] as const

const ALPHA = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA = { id: 2, name: 'Équipe Beta', archived: false }

interface FakeBackend {
  authenticated: boolean
  selectedTeamId: number | null
  teams: { id: number; name: string; archived: boolean }[]
}

interface RecordedCall {
  method: string
  url: string
  body: unknown
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function answer(backend: FakeBackend, method: string, url: string, body: unknown): Response {
  if (url === '/api/health') {
    return jsonResponse(200, { status: 'ok', database: 'ok' })
  }

  if (url === '/api/me' && method === 'GET') {
    return backend.authenticated
      ? jsonResponse(200, { id: 1, email: 'bob@example.com', name: 'Bob', avatar: null })
      : jsonResponse(401, { error: 'Authentication required.' })
  }

  if (!backend.authenticated) {
    return jsonResponse(401, { error: 'Authentication required.' })
  }

  if (url === '/api/me/preferences' && method === 'GET') {
    return jsonResponse(200, { selectedTeamId: backend.selectedTeamId })
  }

  if (url === '/api/me/selected-team' && method === 'PUT') {
    const teamId = (body as { teamId: number | null }).teamId
    if (teamId === null) {
      backend.selectedTeamId = null
      return jsonResponse(204)
    }
    if (!backend.teams.some((team) => team.id === teamId)) {
      return jsonResponse(404, { error: 'Team not found.' })
    }
    backend.selectedTeamId = teamId
    return jsonResponse(204)
  }

  if (url.split('?')[0] === '/api/teams' && method === 'GET') {
    const includeArchived = url.includes('includeArchived=true')
    return jsonResponse(200, includeArchived ? backend.teams : backend.teams.filter((team) => !team.archived))
  }

  return jsonResponse(404, { error: 'Not found.' })
}

/** Installs the fake backend as global fetch and returns it with the recorded calls. */
function installBackend(overrides: Partial<FakeBackend> = {}) {
  const backend: FakeBackend = {
    authenticated: true,
    selectedTeamId: null,
    teams: [ALPHA, BETA],
    ...overrides,
  }
  const calls: RecordedCall[] = []
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
    const method = (init?.method ?? 'GET').toUpperCase()
    const body = typeof init?.body === 'string' ? JSON.parse(init.body) : undefined
    calls.push({ method, url, body })
    return answer(backend, method, url, body)
  })
  vi.stubGlobal('fetch', fetchMock)
  return { backend, calls }
}

/** Mounts the application like a new connection and waits for the initial requests. */
async function openApp() {
  const { wrapper } = await mountApp()
  return wrapper
}

describe('navigation principale (TASK 069)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  describe('sections', () => {
    it('lists every main section in the navigation', async () => {
      installBackend()

      const wrapper = await openApp()

      for (const section of SECTIONS) {
        const item = wrapper.get(`[data-testid="nav-${section.key}"]`)
        expect(item.text()).toContain(section.label)
      }
    })

    it.each(SECTIONS)('opens the "$label" section from the navigation', async ({ key, label }) => {
      installBackend()
      const wrapper = await openApp()

      await wrapper.get(`[data-testid="nav-${key}"]`).trigger('click')
      await flushPromises()

      expect(wrapper.get(`[data-testid="nav-${key}"]`).attributes('aria-current')).toBe('page')
      expect(wrapper.get('[data-testid="section-title"]').text()).toContain(label)
    })

    it('makes the sections reachable for any active developer, whether or not a team is selected', async () => {
      installBackend({ selectedTeamId: null })

      const wrapper = await openApp()

      for (const section of SECTIONS) {
        expect(wrapper.find(`[data-testid="nav-${section.key}"]`).exists()).toBe(true)
      }
    })

    it('shows no navigation to an anonymous visitor or a deactivated account', async () => {
      installBackend({ authenticated: false })

      const wrapper = await openApp()

      for (const section of SECTIONS) {
        expect(wrapper.find(`[data-testid="nav-${section.key}"]`).exists()).toBe(false)
      }
    })
  })

  describe('equipe sélectionnée', () => {
    it('shows the selected team name', async () => {
      installBackend({ selectedTeamId: BETA.id })

      const wrapper = await openApp()

      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    })

    it('restores the team selected in a previous connection, from the server, without any browser storage', async () => {
      // A previous connection selected Beta: the server keeps it.
      installBackend({ selectedTeamId: BETA.id })

      const wrapper = await openApp()

      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
      expect(localStorage.length).toBe(0)
    })

    it('does not select a team automatically when none was chosen', async () => {
      const { calls } = installBackend({ selectedTeamId: null })

      const wrapper = await openApp()

      expect(calls.some((call) => call.method === 'PUT')).toBe(false)
      const selected = wrapper.get('[data-testid="selected-team"]').text()
      expect(selected).not.toContain(ALPHA.name)
      expect(selected).not.toContain(BETA.name)
    })

    it('offers the active teams in the team switcher', async () => {
      installBackend({ selectedTeamId: ALPHA.id })

      const wrapper = await openApp()
      const options = wrapper.findAll('[data-testid="team-switcher"] option').map((option) => option.text())

      expect(options.join('|')).toContain(ALPHA.name)
      expect(options.join('|')).toContain(BETA.name)
    })
  })

  describe('changement d\'équipe', () => {
    it('changes the selected team from the switcher and stores it on the server', async () => {
      const { backend, calls } = installBackend({ selectedTeamId: ALPHA.id })
      const wrapper = await openApp()

      await wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
      await flushPromises()

      const put = calls.find((call) => call.method === 'PUT' && call.url === '/api/me/selected-team')
      expect(put?.body).toEqual({ teamId: BETA.id })
      expect(backend.selectedTeamId).toBe(BETA.id)
      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    })
  })
})
