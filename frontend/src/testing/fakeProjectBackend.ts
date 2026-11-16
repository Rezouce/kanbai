import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake project API (TASK 020 contract, see tests/Functional/ProjectManagement/ProjectApiTest.php),
 * installed on top of the current global fetch (e.g. installAccountBackend): requests under
 * /api/projects are answered here, any other request is passed to the previous fetch.
 *
 * - GET    /api/projects[?includeArchived=1]  -> 200, active (or all) projects ordered by name;
 * - GET    /api/projects?q=x                  -> 200, ACTIVE projects whose name contains x
 *                                               (trimmed, case-insensitive), at most 20;
 *                                               with includeArchived=1, archived ones too
 *                                               (marked "archived": true, TASK 167);
 * - POST   /api/projects {name, url?}         -> 201 | 409 {"error"} name used | 422 invalid;
 * - PATCH  /api/projects/{id} {name?, url?}   -> 200 | 404 | 409 | 422;
 * - DELETE /api/projects/{id}                 -> 204 | 409 {"error"} when tasks reference it;
 * - POST   /api/projects/{id}/archive|reactivate -> 200.
 * Validation errors (422) mimic Symfony's body: {"title", "detail", "violations": [...]}.
 */

export interface FakeProject {
  id: number
  name: string
  url: string | null
  archived: boolean
}

export interface FakeProjectBackend {
  projects: FakeProject[]
  /** Ids of the projects referenced by at least one task (deletion refused). */
  withTasks: number[]
  nextId: number
}

export const HAS_TASKS_ERROR = 'This project is referenced by tasks: archive it instead.'
export const NAME_USED_ERROR = 'A project with this name already exists.'

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function view(project: FakeProject): FakeProject {
  return { ...project }
}

function sorted(projects: FakeProject[]): FakeProject[] {
  return [...projects].sort((a, b) => a.name.localeCompare(b.name)).map(view)
}

function normalizeUrl(url: unknown): string | null {
  if (typeof url !== 'string' || url.trim() === '') {
    return null
  }
  return url.trim()
}

function invalid(detail: string): Response {
  return jsonResponse(422, {
    title: 'Validation Failed',
    detail,
    violations: [{ propertyPath: 'name', title: detail }],
  })
}

function validate(name: string | undefined, url: string | null): Response | null {
  if (name !== undefined && (name.trim() === '' || name.trim().length > 255)) {
    return invalid('name: This value should not be blank.')
  }
  if (url !== null && !/^https?:\/\/[^\s/?#]+([/?#][^\s]*)?$/i.test(url)) {
    return invalid('url: This value is not a valid URL.')
  }
  return null
}

function nameUsed(backend: FakeProjectBackend, name: string, exceptId?: number): boolean {
  const lower = name.trim().toLowerCase()
  return backend.projects.some((project) => project.id !== exceptId && project.name.toLowerCase() === lower)
}

function answer(backend: FakeProjectBackend, method: string, url: string, body: unknown): Response {
  const parsed = new URL(url, 'http://localhost')
  const path = parsed.pathname

  if (path === '/api/projects' && method === 'GET') {
    const q = (parsed.searchParams.get('q') ?? '').trim().toLowerCase()
    const includeArchived = ['1', 'true'].includes(parsed.searchParams.get('includeArchived') ?? '')
    if (q !== '') {
      return jsonResponse(
        200,
        sorted(
          backend.projects.filter((p) => (includeArchived || !p.archived) && p.name.toLowerCase().includes(q)),
        ).slice(0, 20),
      )
    }
    return jsonResponse(200, sorted(backend.projects.filter((p) => includeArchived || !p.archived)))
  }

  if (path === '/api/projects' && method === 'POST') {
    const payload = (body ?? {}) as { name?: unknown; url?: unknown }
    const name = typeof payload.name === 'string' ? payload.name : ''
    const urlValue = normalizeUrl(payload.url)
    const error = validate(name, urlValue)
    if (error !== null) {
      return error
    }
    if (nameUsed(backend, name)) {
      return jsonResponse(409, { error: NAME_USED_ERROR })
    }
    const project: FakeProject = { id: backend.nextId++, name: name.trim(), url: urlValue, archived: false }
    backend.projects.push(project)
    return jsonResponse(201, view(project))
  }

  const match = path.match(/^\/api\/projects\/(\d+)(\/archive|\/reactivate)?$/)
  if (match === null) {
    return jsonResponse(404, { error: 'Not found.' })
  }
  const project = backend.projects.find((p) => p.id === Number(match[1]))
  if (project === undefined) {
    return jsonResponse(404, { error: 'Project not found.' })
  }

  if (match[2] === '/archive' && method === 'POST') {
    project.archived = true
    return jsonResponse(200, view(project))
  }
  if (match[2] === '/reactivate' && method === 'POST') {
    project.archived = false
    return jsonResponse(200, view(project))
  }
  if (match[2] !== undefined) {
    return jsonResponse(405, { error: 'Method not allowed.' })
  }

  if (method === 'GET') {
    return jsonResponse(200, view(project))
  }

  if (method === 'PATCH') {
    const payload = (body ?? {}) as { name?: unknown; url?: unknown }
    const name = typeof payload.name === 'string' ? payload.name : undefined
    const urlValue = 'url' in payload ? normalizeUrl(payload.url) : project.url
    const error = validate(name, urlValue)
    if (error !== null) {
      return error
    }
    if (name !== undefined && nameUsed(backend, name, project.id)) {
      return jsonResponse(409, { error: NAME_USED_ERROR })
    }
    if (name !== undefined) {
      project.name = name.trim()
    }
    project.url = urlValue
    return jsonResponse(200, view(project))
  }

  if (method === 'DELETE') {
    if (backend.withTasks.includes(project.id)) {
      return jsonResponse(409, { error: HAS_TASKS_ERROR })
    }
    backend.projects = backend.projects.filter((p) => p.id !== project.id)
    return jsonResponse(204)
  }

  return jsonResponse(405, { error: 'Method not allowed.' })
}

/**
 * Installs the fake project API on top of the current global fetch (install the account backend
 * first when the whole app is mounted). Returns the backend state and the project calls only.
 */
export function installProjectBackend(overrides: Partial<FakeProjectBackend> = {}): {
  backend: FakeProjectBackend
  calls: RecordedCall[]
} {
  const projects = (overrides.projects ?? []).map(view)
  const backend: FakeProjectBackend = {
    withTasks: [],
    nextId: Math.max(0, ...projects.map((p) => p.id)) + 1,
    ...overrides,
    projects,
  }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      if (path !== '/api/projects' && !path.startsWith('/api/projects/')) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return answer(backend, method, url, body)
    }),
  )

  return { backend, calls }
}

/** The project calls whose method and path (query string excluded) match. */
export function callsTo(calls: RecordedCall[], method: string, path: string): RecordedCall[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === path)
}

/** The value of a query parameter of a recorded call (decoded), or null. */
export function queryParam(call: RecordedCall, name: string): string | null {
  return new URL(call.url, 'http://localhost').searchParams.get(name)
}
