import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake API of the task creation form (TASK 085), installed on top of the current global fetch
 * (install installAccountBackend, then installProjectBackend first): the requests below are
 * answered here, any other request is passed to the previous fetch. Contract: see
 * tests/Functional/TaskCreation/TaskCreationApiTest.php and TaskCreationFormJourneyTest.php.
 *
 * - GET  /api/teams/{id}/task-types -> 200 [{taskType: {id, name}, requiredApprovals,
 *        storyPointsRequired}] ordered by type name (the types associated with the team);
 * - GET  /api/teams/{id}/backlog[?...] -> 200 {team: {id, name}, items: [task JSON +
 *        inActiveSprint]} ordered by backlogPosition ASC (first = top of the backlog);
 * - POST /api/tasks {title, teamId, typeId, projectId? | projectName?, description?, dod?,
 *        storyPoints?} -> 201 the task JSON (status "todo", no assignee, position = minimum of
 *        the team backlog - 1, i.e. first). Refusals, like the real API:
 *        - 422 problem+json {title, detail, violations: [{propertyPath, title}]} for a blank
 *          title, a missing teamId / typeId, negative story points;
 *        - 422 {"error", "field"} for a domain refusal: field "project" (none, both, archived
 *          name, unknown id), "team" (unknown or archived), "type" (not associated with the team).
 *        `nextResponse`, when set, is returned (once) instead of handling the POST.
 *        TASK 197: the 201 answer adds `projectCreated` (true iff a new projectName created the
 *        project in `projects`).
 * - DELETE /api/projects/{id}, for a project of `projects` only (any other id goes to the
 *        previous fetch): 409 {"error"} when a task of `backlogs` references it, else 204 and
 *        the project is removed from `projects`.
 */

type Json = Record<string, unknown>

export interface FakeCreationType {
  id: number
  name: string
}

export interface FakeCreationTeam {
  id: number
  name: string
  archived: boolean
}

export interface FakeCreationProject {
  id: number
  name: string
  archived: boolean
}

export interface FakeTaskCreationBackend {
  teams: FakeCreationTeam[]
  types: FakeCreationType[]
  /** Type ids associated with each team id. */
  associations: Record<number, number[]>
  projects: FakeCreationProject[]
  /** Backlog task JSON by team id (any order, served sorted by backlogPosition). */
  backlogs: Record<number, Json[]>
  nextTaskId: number
  nextProjectId: number
  nextResponse: { status: number; body: unknown } | null
}

export const CREATOR = { id: 1, name: 'Bob', avatar: null }

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

export function violation(propertyPath: string, title: string): Response {
  return jsonResponse(422, {
    type: 'https://symfony.com/errors/validation',
    title: 'Validation Failed',
    status: 422,
    detail: `${propertyPath}: ${title}`,
    violations: [{ propertyPath, title }],
  })
}

/** A backlog task JSON (task JSON of the API + inActiveSprint), then the overrides. */
export function backlogTask(id: number, team: FakeCreationTeam, overrides: Json = {}): Json {
  return {
    id,
    title: `Task ${id}`,
    description: null,
    dod: null,
    project: { id: 30, name: 'Kanbai' },
    team: { id: team.id, name: team.name },
    type: { id: 50, name: 'Feature' },
    storyPoints: null,
    status: 'todo',
    backlogPosition: 0,
    blocked: false,
    readyForWork: false,
    approvalCount: 0,
    requiredApprovals: 2,
    creator: CREATOR,
    assignees: [],
    createdAt: '2026-11-01T08:00:00.000+00:00',
    updatedAt: '2026-11-01T08:00:00.000+00:00',
    inActiveSprint: false,
    ...overrides,
  }
}

function create(backend: FakeTaskCreationBackend, body: unknown): Response {
  const payload = (body ?? {}) as Json
  const title = typeof payload.title === 'string' ? payload.title.trim() : ''
  if (title === '') {
    return violation('title', 'This value should not be blank.')
  }
  if (typeof payload.teamId !== 'number') {
    return violation('teamId', 'This value should not be null.')
  }
  if (typeof payload.typeId !== 'number') {
    return violation('typeId', 'This value should not be null.')
  }
  if (payload.storyPoints !== undefined && payload.storyPoints !== null) {
    if (typeof payload.storyPoints !== 'number') {
      return violation('storyPoints', 'This value should be of type float.')
    }
    if (payload.storyPoints < 0) {
      return violation('storyPoints', 'This value should be either positive or zero.')
    }
  }

  const hasId = payload.projectId !== undefined && payload.projectId !== null
  const hasName = payload.projectName !== undefined && payload.projectName !== null
  if (hasId === hasName) {
    return jsonResponse(422, { error: 'A task needs exactly one of a project id or a project name.', field: 'project' })
  }
  let project: FakeCreationProject | undefined
  let projectCreated = false
  if (hasId) {
    project = backend.projects.find((p) => p.id === payload.projectId)
    if (project === undefined) {
      return jsonResponse(422, { error: `Project ${String(payload.projectId)} not found.`, field: 'project' })
    }
  } else {
    const name = String(payload.projectName).trim()
    if (name === '') {
      return jsonResponse(422, { error: 'The project name cannot be blank.', field: 'project' })
    }
    project = backend.projects.find((p) => p.name.toLowerCase() === name.toLowerCase())
    if (project === undefined) {
      project = { id: backend.nextProjectId++, name, archived: false }
      backend.projects.push(project)
      projectCreated = true
    }
  }
  if (project.archived) {
    return jsonResponse(422, {
      error: `Project "${project.name}" is archived: reactivate it to put tasks in it.`,
      field: 'project',
    })
  }

  const team = backend.teams.find((t) => t.id === payload.teamId)
  if (team === undefined) {
    return jsonResponse(422, { error: `Team ${String(payload.teamId)} not found.`, field: 'team' })
  }
  if (team.archived) {
    return jsonResponse(422, { error: `Team "${team.name}" is archived.`, field: 'team' })
  }
  const type = backend.types.find((t) => t.id === payload.typeId)
  if (type === undefined) {
    return jsonResponse(422, { error: `Task type ${String(payload.typeId)} not found.`, field: 'type' })
  }
  if (!(backend.associations[team.id] ?? []).includes(type.id)) {
    return jsonResponse(422, {
      error: `Task type "${type.name}" is not associated with team "${team.name}".`,
      field: 'type',
    })
  }

  const backlog = (backend.backlogs[team.id] ??= [])
  const minimum = backlog.reduce((min, task) => Math.min(min, Number(task.backlogPosition)), Infinity)
  const task = backlogTask(backend.nextTaskId++, team, {
    title,
    description: payload.description ?? null,
    dod: payload.dod ?? null,
    project: { id: project.id, name: project.name },
    type: { id: type.id, name: type.name },
    storyPoints: payload.storyPoints ?? null,
    backlogPosition: backlog.length === 0 ? 0 : minimum - 1,
    createdAt: '2026-11-06T10:00:00.000+00:00',
    updatedAt: '2026-11-06T10:00:00.000+00:00',
  })
  backlog.push(task)
  const { inActiveSprint: _ignored, ...json } = task
  return jsonResponse(201, { ...json, projectCreated })
}

function answer(backend: FakeTaskCreationBackend, method: string, path: string, body: unknown): Response {
  if (path === '/api/tasks' && method === 'POST') {
    if (backend.nextResponse !== null) {
      const { status, body: responseBody } = backend.nextResponse
      backend.nextResponse = null
      return jsonResponse(status, responseBody)
    }
    return create(backend, body)
  }

  const projectPath = /^\/api\/projects\/(\d+)$/.exec(path)
  if (projectPath !== null && method === 'DELETE') {
    const id = Number(projectPath[1])
    const referenced = Object.values(backend.backlogs).some((tasks) =>
      tasks.some((task) => (task.project as { id?: unknown } | undefined)?.id === id),
    )
    if (referenced) {
      return jsonResponse(409, { error: 'This project is referenced by tasks: archive it instead.' })
    }
    backend.projects = backend.projects.filter((project) => project.id !== id)
    return jsonResponse(204)
  }

  const types = /^\/api\/teams\/(\d+)\/task-types$/.exec(path)
  if (types !== null && method === 'GET') {
    const team = backend.teams.find((t) => t.id === Number(types[1]))
    if (team === undefined) {
      return jsonResponse(404, { error: 'Team not found.' })
    }
    const associated = backend.types
      .filter((type) => (backend.associations[team.id] ?? []).includes(type.id))
      .sort((a, b) => a.name.localeCompare(b.name))
      .map((type) => ({ taskType: { ...type }, requiredApprovals: 2, storyPointsRequired: false }))
    return jsonResponse(200, associated)
  }

  const backlog = /^\/api\/teams\/(\d+)\/backlog$/.exec(path)
  if (backlog !== null && method === 'GET') {
    const team = backend.teams.find((t) => t.id === Number(backlog[1]))
    if (team === undefined) {
      return jsonResponse(404, { error: 'Team not found.' })
    }
    const items = [...(backend.backlogs[team.id] ?? [])].sort(
      (a, b) => Number(a.backlogPosition) - Number(b.backlogPosition),
    )
    return jsonResponse(200, { team: { id: team.id, name: team.name }, items })
  }

  return jsonResponse(404, { error: 'Not found.' })
}

function handles(backend: FakeTaskCreationBackend, method: string, path: string): boolean {
  const projectPath = /^\/api\/projects\/(\d+)$/.exec(path)
  if (projectPath !== null && method === 'DELETE') {
    return backend.projects.some((project) => project.id === Number(projectPath[1]))
  }
  return (
    (path === '/api/tasks' && method === 'POST') ||
    /^\/api\/teams\/\d+\/(task-types|backlog)$/.test(path)
  )
}

/**
 * Installs the fake creation API on top of the current global fetch. Returns the backend state
 * and the calls answered here only.
 */
export function installTaskCreationBackend(overrides: Partial<FakeTaskCreationBackend> = {}): {
  backend: FakeTaskCreationBackend
  calls: RecordedCall[]
} {
  const backend: FakeTaskCreationBackend = {
    teams: [],
    types: [],
    associations: {},
    projects: [],
    backlogs: {},
    nextTaskId: 500,
    nextProjectId: 900,
    nextResponse: null,
    ...overrides,
  }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      if (!handles(backend, method, path)) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return answer(backend, method, path, body)
    }),
  )

  return { backend, calls }
}
