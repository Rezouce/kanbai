import { vi } from 'vitest'
import { installAccountBackend, type FakeAccountBackend, type RecordedCall } from './fakeAccountBackend'

/**
 * Fake backend of the account settings page and of the developer list (TASK 081), installed as
 * global fetch on top of the shell backend (fakeAccountBackend: /api/health, /api/me/preferences,
 * /api/teams, ...). It answers the real routes with the real status codes and bodies:
 * - GET /api/me: 200 DeveloperView {"id", "email", "name", "avatar"} of the current developer.
 * - GET /api/me/settings: 200 {"id", "email", "name", "avatar", "mcpToken"} (the only response
 *   carrying the MCP token).
 * - PATCH /api/me {"name"}: 200 DeveloperView with the trimmed name; 422 (violations) when blank.
 *   Any other field is ignored (email, password, mcpToken are read-only).
 * - POST /api/me/avatar (multipart, file field "avatar"): 200 DeveloperView whose avatar URL
 *   carries a new cache-buster ("/api/developers/{id}/avatar?v=N"); 422 (violations) for a file
 *   that is not an image (previous avatar kept).
 * - GET /api/developers: every developer, deactivated ones included, ordered by name:
 *   DeveloperStatusView {"id", "email", "name", "avatar", "active"}.
 * - GET /api/developers/assignable: the active developers only (same shape).
 * - POST /api/developers/{id}/deactivate | reactivate: 200 DeveloperStatusView (idempotent);
 *   409 {"error"} when deactivating oneself; 404 {"error"} for an unknown developer.
 * - Team screen (for the assignment candidates): GET /api/teams/management,
 *   GET /api/teams/{id}/members, PUT /api/teams/{id}/members/{devId}.
 */

export interface FakeDeveloper {
  id: number
  email: string
  name: string
  avatar: string | null
  active: boolean
}

export const CURRENT_ID = 1
export const MCP_TOKEN = 'mcp_' + 'z'.repeat(43)
export const SELF_DEACTIVATION_ERROR = 'You cannot deactivate your own account.'

export const BOB: FakeDeveloper = { id: CURRENT_ID, email: 'bob@example.com', name: 'Bob', avatar: '/api/developers/1/avatar?v=1', active: true }
export const ALICE: FakeDeveloper = { id: 2, email: 'alice@example.com', name: 'Alice', avatar: '/api/developers/2/avatar?v=1', active: true }
export const CAROL: FakeDeveloper = { id: 3, email: 'carol@example.com', name: 'Carol', avatar: null, active: true }
export const DORA: FakeDeveloper = { id: 4, email: 'dora@example.com', name: 'Dora', avatar: null, active: false }

export interface FakeDevelopersBackend extends FakeAccountBackend {
  developers: FakeDeveloper[]
  mcpToken: string
  /** Team id => member ids (team screen). */
  memberships: Record<number, number[]>
  /** Uploaded avatar files, in order. */
  uploadedAvatars: File[]
}

export interface DevelopersCall extends RecordedCall {
  form: FormData | null
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: new Headers(body === undefined ? {} : { 'Content-Type': 'application/json' }),
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function violations(propertyPath: string, title: string): unknown {
  return {
    type: 'https://symfony.com/errors/validation',
    title: 'Validation Failed',
    detail: `${propertyPath}: ${title}`,
    violations: [{ propertyPath, title }],
  }
}

const view = ({ id, email, name, avatar }: FakeDeveloper) => ({ id, email, name, avatar })
const statusView = ({ id, email, name, avatar, active }: FakeDeveloper) => ({ id, email, name, avatar, active })

function answer(backend: FakeDevelopersBackend, method: string, path: string, body: unknown, form: FormData | null): Response | null {
  const me = backend.developers.find((developer) => developer.id === CURRENT_ID)!
  let match: RegExpMatchArray | null

  if (path === '/api/me' && method === 'GET') {
    return backend.authenticated ? jsonResponse(200, view(me)) : jsonResponse(401, { error: 'Authentication required.' })
  }
  if (!path.startsWith('/api/') || path === '/api/health') {
    return null
  }
  if (!backend.authenticated) {
    return jsonResponse(401, { error: 'Authentication required.' })
  }

  if (path === '/api/me/settings' && method === 'GET') {
    return jsonResponse(200, { ...view(me), mcpToken: backend.mcpToken })
  }
  if (path === '/api/me' && method === 'PATCH') {
    const name = String((body as { name?: unknown } | undefined)?.name ?? '').trim()
    if (name === '') {
      return jsonResponse(422, violations('name', 'This value should not be blank.'))
    }
    me.name = name
    return jsonResponse(200, view(me))
  }
  if (path === '/api/me/avatar' && method === 'POST') {
    const file = form?.get('avatar')
    if (!(file instanceof File) || !file.type.startsWith('image/')) {
      return jsonResponse(422, violations('avatar', 'This file is not a valid image.'))
    }
    backend.uploadedAvatars.push(file)
    me.avatar = `/api/developers/${me.id}/avatar?v=${backend.uploadedAvatars.length + 1}`
    return jsonResponse(200, view(me))
  }

  const sorted = () => [...backend.developers].sort((a, b) => a.name.localeCompare(b.name))
  if (path === '/api/developers' && method === 'GET') {
    return jsonResponse(200, sorted().map(statusView))
  }
  if (path === '/api/developers/assignable' && method === 'GET') {
    return jsonResponse(200, sorted().filter((developer) => developer.active).map(statusView))
  }
  if ((match = path.match(/^\/api\/developers\/(\d+)\/(deactivate|reactivate)$/)) && method === 'POST') {
    const target = backend.developers.find((developer) => developer.id === Number(match![1]))
    if (!target) {
      return jsonResponse(404, { error: 'Developer not found.' })
    }
    if (match[2] === 'deactivate') {
      if (target.id === CURRENT_ID) {
        return jsonResponse(409, { error: SELF_DEACTIVATION_ERROR })
      }
      target.active = false
    } else {
      target.active = true
    }
    return jsonResponse(200, statusView(target))
  }

  if (path === '/api/teams/management' && method === 'GET') {
    return jsonResponse(
      200,
      backend.teams.map((team) => ({ ...team, actions: { archive: false, reactivate: team.archived, delete: true } })),
    )
  }
  if ((match = path.match(/^\/api\/teams\/(\d+)\/members$/)) && method === 'GET') {
    const ids = backend.memberships[Number(match[1])] ?? []
    return jsonResponse(200, backend.developers.filter((developer) => ids.includes(developer.id)).map(statusView))
  }
  if ((match = path.match(/^\/api\/teams\/(\d+)\/members\/(\d+)$/)) && method === 'PUT') {
    const teamId = Number(match[1])
    const ids = (backend.memberships[teamId] ??= [])
    if (!ids.includes(Number(match[2]))) ids.push(Number(match[2]))
    return jsonResponse(200, backend.developers.filter((developer) => ids.includes(developer.id)).map(statusView))
  }

  return null
}

/**
 * Installs the fake backend as global fetch and returns it with the recorded calls.
 * Defaults: Bob (id 1, current developer, with an avatar), Alice (active, with an avatar), Carol
 * (active) and Dora (deactivated); teams Alpha and Beta, Alpha has Bob as member.
 */
export function installDevelopersBackend(overrides: Partial<FakeDevelopersBackend> = {}): {
  backend: FakeDevelopersBackend
  calls: DevelopersCall[]
} {
  const { backend: account } = installAccountBackend(overrides)
  const accountFetch = globalThis.fetch as (input: RequestInfo | URL, init?: RequestInit) => Promise<Response>

  const backend = Object.assign(account, {
    developers: [BOB, ALICE, CAROL, DORA].map((developer) => ({ ...developer })),
    mcpToken: MCP_TOKEN,
    memberships: { 1: [CURRENT_ID] } as Record<number, number[]>,
    uploadedAvatars: [] as File[],
    ...overrides,
  }) as FakeDevelopersBackend

  const calls: DevelopersCall[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      const form = init?.body instanceof FormData ? init.body : null
      const body = typeof init?.body === 'string' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body, form })
      return answer(backend, method, url.split('?')[0], body, form) ?? accountFetch(input, init)
    }),
  )

  return { backend, calls }
}
