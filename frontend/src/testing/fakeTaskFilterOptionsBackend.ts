import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake API of the choices offered by the task filter bar (TASK 103), installed on top of the
 * current global fetch (install installAccountBackend first when the whole app is mounted: it
 * answers GET /api/teams, the team choices). Answers the real listing routes:
 *
 * - GET /api/projects -> 200 [{id, name, url, archived}] (active projects, ordered by name);
 * - GET /api/task-types -> 200 [{id, name}] (ordered by name);
 * - GET /api/developers -> 200 [{id, email, name, avatar, active}] (every developer, deactivated
 *   ones included: they stay assignees of past tasks);
 * - any other request is passed to the previous fetch.
 */

export interface FilterChoice {
  id: number
  name: string
}

export interface FakeTaskFilterOptionsBackend {
  projects: FilterChoice[]
  types: FilterChoice[]
  developers: FilterChoice[]
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

export function installTaskFilterOptionsBackend(overrides: Partial<FakeTaskFilterOptionsBackend> = {}): {
  backend: FakeTaskFilterOptionsBackend
  calls: RecordedCall[]
} {
  const backend: FakeTaskFilterOptionsBackend = { projects: [], types: [], developers: [], ...overrides }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      if (method === 'GET' && ['/api/projects', '/api/task-types', '/api/developers'].includes(path)) {
        calls.push({ method, url, body: undefined })
        if (path === '/api/projects') {
          return jsonResponse(
            200,
            backend.projects.map((project) => ({ ...project, url: null, archived: false })),
          )
        }
        if (path === '/api/task-types') {
          return jsonResponse(200, backend.types)
        }
        return jsonResponse(
          200,
          backend.developers.map((developer) => ({
            ...developer,
            email: `dev${developer.id}@example.com`,
            avatar: null,
            active: true,
          })),
        )
      }
      if (previous === undefined) {
        return jsonResponse(404, { error: 'Not found.' })
      }
      return previous(input, init)
    }),
  )

  return { backend, calls }
}
