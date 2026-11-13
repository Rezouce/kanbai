import { vi } from 'vitest'

/**
 * Fake backend for the application shell, installed as global fetch. It answers the real routes:
 * - GET /api/health: 200 {"status":"ok","database":"ok"};
 * - GET /api/me: 200 for an active developer, 401 otherwise (deactivated or anonymous);
 * - GET /api/me/preferences: 200 {"selectedTeamId": int|null}, the team kept across logins;
 * - PUT /api/me/selected-team: 204, body {"teamId": int|null} (404 for an unknown team);
 * - GET /api/teams: the active teams; with includeArchived=true, every team (archived ones too).
 * Any other request answers 404 {"error"}: the section views of later tasks may call their own
 * APIs, the shell must survive it.
 */

export interface FakeTeam {
  id: number
  name: string
  archived: boolean
}

export interface FakeAccountBackend {
  authenticated: boolean
  selectedTeamId: number | null
  teams: FakeTeam[]
}

export interface RecordedCall {
  method: string
  url: string
  body: unknown
}

export const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
export const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function answer(backend: FakeAccountBackend, method: string, url: string, body: unknown): Response {
  const path = url.split('?')[0]

  if (path === '/api/health') {
    return jsonResponse(200, { status: 'ok', database: 'ok' })
  }

  if (path === '/api/me' && method === 'GET') {
    return backend.authenticated
      ? jsonResponse(200, { id: 1, email: 'bob@example.com', name: 'Bob', avatar: null })
      : jsonResponse(401, { error: 'Authentication required.' })
  }

  if (!backend.authenticated) {
    return jsonResponse(401, { error: 'Authentication required.' })
  }

  if (path === '/api/me/preferences' && method === 'GET') {
    return jsonResponse(200, { selectedTeamId: backend.selectedTeamId })
  }

  if (path === '/api/me/selected-team' && method === 'PUT') {
    const teamId = (body as { teamId: number | null }).teamId
    if (teamId !== null && !backend.teams.some((team) => team.id === teamId)) {
      return jsonResponse(404, { error: 'Team not found.' })
    }
    backend.selectedTeamId = teamId
    return jsonResponse(204)
  }

  if (path === '/api/teams' && method === 'GET') {
    const includeArchived = new URLSearchParams(url.split('?')[1] ?? '').get('includeArchived') === 'true'
    return jsonResponse(200, includeArchived ? backend.teams : backend.teams.filter((team) => !team.archived))
  }

  return jsonResponse(404, { error: 'Not found.' })
}

/** Installs the fake backend as global fetch and returns it with the recorded calls. */
export function installAccountBackend(overrides: Partial<FakeAccountBackend> = {}): {
  backend: FakeAccountBackend
  calls: RecordedCall[]
} {
  const backend: FakeAccountBackend = {
    authenticated: true,
    selectedTeamId: null,
    teams: [ALPHA, BETA],
    ...overrides,
  }
  const calls: RecordedCall[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return answer(backend, method, url, body)
    }),
  )
  return { backend, calls }
}
