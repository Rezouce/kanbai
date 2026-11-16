import { vi } from 'vitest'

/**
 * Fake backend for the "Types" screen (TASK 084), installed as global fetch. It answers the
 * real routes with the real JSON shapes and messages (see src/Controller/Api/TaskTypeController.php
 * and TeamTaskTypeController.php):
 *
 * - GET    /api/health, /api/me (Alice, id 1), /api/me/preferences: application shell;
 * - GET    /api/task-types -> non-deleted types ordered by name: [{id, name}];
 * - POST   /api/task-types {name} -> 201 {id, name}; PATCH /api/task-types/{id} {name} -> 200;
 *          422 = problem+json {title, detail, violations: [{propertyPath, title}]} (blank or
 *          > 255 characters);
 *          409 {"error"} = name already used (case-insensitive);
 * - GET    /api/task-types/{id}/deletion-impact -> {taskCount, teams: [{id, name, archived,
 *          associated, taskCount}]} (TASK 128: every team associated with the type OR having
 *          tasks of it, ordered by name; associated = associated with the type; taskCount = tasks
 *          of the type in that team, i.e. those which will be reassigned there);
 * - DELETE /api/task-types/{id} -> 204. Body {replacementTaskTypeId}: every task moved, the
 *          replacement associated (default rules) with the concerned teams, the associations of
 *          the type removed (implicit dissociation, TASK 025 prevails), 422 {"error"} invalid
 *          replacement. Without replacement: 409 {"error"} while used by a task; otherwise the
 *          associations of the type (archived teams included) are removed with it (TASK 169);
 * - GET    /api/teams -> active teams, ordered by name; with ?includeArchived=true the archived
 *          ones too (TASK 150); GET /api/teams/{id}/members -> members;
 * - GET    /api/teams/{id}/task-types -> [{taskType: {id, name}, requiredApprovals, storyPointsRequired}]
 *          ordered by type name;
 * - PUT    /api/teams/{id}/task-types/{typeId} -> 201 (default rules 2 / true) or 200 (already
 *          associated); 403 {"error"} non-member; 409 {"error"} archived team;
 * - PATCH  /api/teams/{id}/task-types/{typeId} {requiredApprovals?, storyPointsRequired?} -> 200;
 *          422 problem+json violations (negative or non-integer approvals, non-boolean story points);
 * - DELETE /api/teams/{id}/task-types/{typeId} -> 204; 403 non-member; without body 409 {"error"}
 *          while tasks of the team use the type; body {replacementTaskTypeId, scope: "all"|"unfinished"}
 *          reassigns those tasks first (422 {"error"} replacement not associated with the team).
 *
 * `forbidden` simulates a membership removed meanwhile: the API answers 403 to association and
 * dissociation of that team even though GET members still lists the developer.
 */

export interface FakeType {
  id: number
  name: string
  deleted?: boolean
}

export interface FakeTypeTeam {
  id: number
  name: string
  archived: boolean
}

export interface FakeAssociation {
  teamId: number
  typeId: number
  requiredApprovals: number
  storyPointsRequired: boolean
}

export interface FakeTask {
  id: number
  teamId: number
  typeId: number
  done: boolean
}

export interface FakeDeveloper {
  id: number
  email: string
  name: string
  avatar: string | null
  active: boolean
}

export interface FakeTaskTypeBackend {
  types: FakeType[]
  teams: FakeTypeTeam[]
  members: Record<number, number[]>
  associations: FakeAssociation[]
  tasks: FakeTask[]
  forbidden: number[]
}

export interface TaskTypeCall {
  method: string
  url: string
  body: unknown
}

export const CURRENT_DEVELOPER: FakeDeveloper = { id: 1, email: 'alice@example.com', name: 'Alice', avatar: null, active: true }
export const OTHER_DEVELOPER: FakeDeveloper = { id: 2, email: 'bob@example.com', name: 'Bob', avatar: null, active: true }

export const DUPLICATE_NAME_ERROR = (name: string): string => `A task type named "${name}" already exists.`
export const TOO_LONG_NAME_MESSAGE = 'This value is too long. It should have 255 characters or less.'
export const NEGATIVE_APPROVALS_MESSAGE = 'This value should be either positive or zero.'
export const NOT_MEMBER_ERROR = (team: string): string =>
  `Only members of team "${team}" can associate or dissociate its task types.`
export const STILL_USED_ERROR = (type: string, team: string): string =>
  `Task type "${type}" is still used by tasks of team "${team}" (archived ones included) and cannot be dissociated from it: reassign those tasks to another type of the team.`
export const ARCHIVED_TEAM_ERROR = (team: string): string =>
  `Team "${team}" is archived: no task type can be associated with it, reactivate it first.`
export const SAME_TYPE_ERROR = (type: string): string =>
  `Task type "${type}" cannot replace itself: choose another type of the team.`

function response(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

/**
 * 422 of #[MapRequestPayload] (request validation): problem+json with the violations, the
 * message of each one in "title" (real shape, see tests/Functional/TaskTypeScreens).
 */
function violation(propertyPath: string, title: string): Response {
  return response(422, {
    type: 'https://symfony.com/errors/validation',
    title: 'Validation Failed',
    status: 422,
    detail: `${propertyPath}: ${title}`,
    violations: [{ propertyPath, title, template: title, parameters: {} }],
  })
}

function answer(backend: FakeTaskTypeBackend, nextId: () => number, method: string, url: string, body: unknown): Response {
  const path = url.split('?')[0]
  let match: RegExpMatchArray | null

  const activeTypes = () => backend.types.filter((type) => !type.deleted)
  const findType = (id: number) => activeTypes().find((type) => type.id === id)
  const findTeam = (id: number) => backend.teams.find((team) => team.id === id)
  const typeJson = (type: FakeType) => ({ id: type.id, name: type.name })
  const teamJson = (team: FakeTypeTeam) => ({ id: team.id, name: team.name, archived: team.archived })
  const byName = (a: { name: string }, b: { name: string }) => a.name.localeCompare(b.name)
  const isAssociated = (teamId: number, typeId: number) =>
    backend.associations.some((association) => association.teamId === teamId && association.typeId === typeId)
  const associationJson = (association: FakeAssociation) => ({
    taskType: typeJson(findType(association.typeId)!),
    requiredApprovals: association.requiredApprovals,
    storyPointsRequired: association.storyPointsRequired,
  })
  const isMember = (teamId: number) =>
    (backend.members[teamId] ?? []).includes(CURRENT_DEVELOPER.id) && !backend.forbidden.includes(teamId)
  const validateName = (raw: unknown, excludedId: number | null): Response | string => {
    const name = String((raw as { name?: unknown } | undefined)?.name ?? '').trim()
    if (name === '') return violation('name', 'This value should not be blank.')
    if (name.length > 255) return violation('name', TOO_LONG_NAME_MESSAGE)
    const duplicate = activeTypes().find(
      (type) => type.id !== excludedId && type.name.toLowerCase() === name.toLowerCase(),
    )
    if (duplicate) return response(409, { error: DUPLICATE_NAME_ERROR(name) })
    return name
  }

  if (path === '/api/health') return response(200, { status: 'ok', database: 'ok' })
  if (path === '/api/me' && method === 'GET') {
    return response(200, { id: CURRENT_DEVELOPER.id, email: CURRENT_DEVELOPER.email, name: CURRENT_DEVELOPER.name, avatar: null })
  }
  if (path === '/api/me/preferences') return response(200, { selectedTeamId: null })

  if (path === '/api/teams' && method === 'GET') {
    const includeArchived = /[?&]includeArchived=true(&|$)/.test(url)
    return response(200, backend.teams.filter((team) => includeArchived || !team.archived).sort(byName).map(teamJson))
  }

  if (path === '/api/task-types' && method === 'GET') {
    return response(200, [...activeTypes()].sort(byName).map(typeJson))
  }
  if (path === '/api/task-types' && method === 'POST') {
    const name = validateName(body, null)
    if (typeof name !== 'string') return name
    const type: FakeType = { id: nextId(), name }
    backend.types.push(type)
    return response(201, typeJson(type))
  }

  if ((match = path.match(/^\/api\/task-types\/(\d+)\/deletion-impact$/)) && method === 'GET') {
    const type = findType(Number(match[1]))
    if (!type) return response(404, { error: 'Task type not found.' })
    const tasksOfType = backend.tasks.filter((task) => task.typeId === type.id)
    const concerned = new Set([
      ...backend.associations.filter((association) => association.typeId === type.id).map((association) => association.teamId),
      ...tasksOfType.map((task) => task.teamId),
    ])
    const teams = [...concerned]
      .map((teamId) => findTeam(teamId)!)
      .sort(byName)
      .map((team) => ({
        ...teamJson(team),
        associated: isAssociated(team.id, type.id),
        taskCount: tasksOfType.filter((task) => task.teamId === team.id).length,
      }))
    return response(200, { taskCount: tasksOfType.length, teams })
  }

  if ((match = path.match(/^\/api\/task-types\/(\d+)$/))) {
    const type = findType(Number(match[1]))
    if (!type) return response(404, { error: 'Task type not found.' })
    if (method === 'GET') return response(200, typeJson(type))
    if (method === 'PATCH') {
      const name = validateName(body, type.id)
      if (typeof name !== 'string') return name
      type.name = name
      return response(200, typeJson(type))
    }
    if (method === 'DELETE') {
      const replacementId = (body as { replacementTaskTypeId?: number } | undefined)?.replacementTaskTypeId
      if (replacementId === undefined || replacementId === null) {
        if (backend.tasks.some((task) => task.typeId === type.id)) {
          return response(409, {
            error: `Task type "${type.name}" is still used by at least one task (archived ones included) and cannot be deleted: reassign those tasks to another type first.`,
          })
        }
        backend.associations = backend.associations.filter((association) => association.typeId !== type.id)
        type.deleted = true
        return response(204)
      }
      if (replacementId === type.id) return response(422, { error: SAME_TYPE_ERROR(type.name) })
      const replacement = findType(replacementId)
      if (!replacement) return response(422, { error: 'Replacement task type not found.' })
      const concerned = new Set([
        ...backend.associations.filter((association) => association.typeId === type.id).map((association) => association.teamId),
        ...backend.tasks.filter((task) => task.typeId === type.id).map((task) => task.teamId),
      ])
      for (const teamId of concerned) {
        if (!isAssociated(teamId, replacement.id)) {
          backend.associations.push({ teamId, typeId: replacement.id, requiredApprovals: 2, storyPointsRequired: true })
        }
      }
      backend.tasks.filter((task) => task.typeId === type.id).forEach((task) => (task.typeId = replacement.id))
      backend.associations = backend.associations.filter((association) => association.typeId !== type.id)
      type.deleted = true
      return response(204)
    }
  }

  if ((match = path.match(/^\/api\/teams\/(\d+)\/members$/)) && method === 'GET') {
    const developers = [CURRENT_DEVELOPER, OTHER_DEVELOPER]
    return response(200, developers.filter((developer) => (backend.members[Number(match![1])] ?? []).includes(developer.id)))
  }

  if ((match = path.match(/^\/api\/teams\/(\d+)\/task-types$/)) && method === 'GET') {
    const team = findTeam(Number(match[1]))
    if (!team) return response(404, { error: 'Team not found.' })
    return response(
      200,
      backend.associations
        .filter((association) => association.teamId === team.id && findType(association.typeId))
        .sort((a, b) => findType(a.typeId)!.name.localeCompare(findType(b.typeId)!.name))
        .map(associationJson),
    )
  }

  if ((match = path.match(/^\/api\/teams\/(\d+)\/task-types\/(\d+)$/))) {
    const team = findTeam(Number(match[1]))
    if (!team) return response(404, { error: 'Team not found.' })
    const type = findType(Number(match[2]))
    if (!type) return response(404, { error: 'Task type not found.' })
    const existing = backend.associations.find((association) => association.teamId === team.id && association.typeId === type.id)

    if (method === 'PUT') {
      if (!isMember(team.id)) return response(403, { error: NOT_MEMBER_ERROR(team.name) })
      if (team.archived) return response(409, { error: ARCHIVED_TEAM_ERROR(team.name) })
      if (existing) return response(200, associationJson(existing))
      const association: FakeAssociation = { teamId: team.id, typeId: type.id, requiredApprovals: 2, storyPointsRequired: true }
      backend.associations.push(association)
      return response(201, associationJson(association))
    }

    if (method === 'PATCH') {
      const payload = (body ?? {}) as { requiredApprovals?: unknown; storyPointsRequired?: unknown }
      if (
        payload.requiredApprovals !== undefined &&
        (typeof payload.requiredApprovals !== 'number' || !Number.isInteger(payload.requiredApprovals))
      ) {
        return violation('requiredApprovals', 'This value should be of type int.')
      }
      if (typeof payload.requiredApprovals === 'number' && payload.requiredApprovals < 0) {
        return violation('requiredApprovals', NEGATIVE_APPROVALS_MESSAGE)
      }
      if (payload.storyPointsRequired !== undefined && typeof payload.storyPointsRequired !== 'boolean') {
        return violation('storyPointsRequired', 'This value should be of type bool.')
      }
      if (!existing) return response(404, { error: `Task type "${type.name}" is not associated with team "${team.name}".` })
      if (typeof payload.requiredApprovals === 'number') existing.requiredApprovals = payload.requiredApprovals
      if (typeof payload.storyPointsRequired === 'boolean') existing.storyPointsRequired = payload.storyPointsRequired
      return response(200, associationJson(existing))
    }

    if (method === 'DELETE') {
      const payload = (body ?? {}) as { replacementTaskTypeId?: unknown; scope?: unknown }
      const hasReplacement = payload.replacementTaskTypeId !== undefined && payload.replacementTaskTypeId !== null
      const hasScope = payload.scope !== undefined && payload.scope !== null
      if (hasReplacement !== hasScope || (hasScope && payload.scope !== 'all' && payload.scope !== 'unfinished')) {
        return violation('scope', 'The reassignment scope ("all" or "unfinished") is required with a replacement task type.')
      }
      if (!isMember(team.id)) return response(403, { error: NOT_MEMBER_ERROR(team.name) })
      const used = backend.tasks.filter((task) => task.teamId === team.id && task.typeId === type.id)
      if (!hasReplacement) {
        if (used.length > 0) return response(409, { error: STILL_USED_ERROR(type.name, team.name) })
      } else {
        const replacement = findType(Number(payload.replacementTaskTypeId))
        if (!replacement) return response(422, { error: 'Replacement task type not found.' })
        if (replacement.id === type.id) return response(422, { error: SAME_TYPE_ERROR(type.name) })
        if (!isAssociated(team.id, replacement.id)) {
          return response(422, {
            error: `Task type "${replacement.name}" is not associated with team "${team.name}" and cannot be used as a replacement: associate it first.`,
          })
        }
        used
          .filter((task) => payload.scope === 'all' || !task.done)
          .forEach((task) => (task.typeId = replacement.id))
      }
      backend.associations = backend.associations.filter((association) => association !== existing)
      return response(204)
    }
  }

  return response(404, { error: 'Not found.' })
}

/** Installs the fake backend as global fetch and returns it with the recorded calls. */
export function installTaskTypeBackend(initial: Partial<FakeTaskTypeBackend> = {}): {
  backend: FakeTaskTypeBackend
  calls: TaskTypeCall[]
} {
  const backend: FakeTaskTypeBackend = {
    types: (initial.types ?? []).map((type) => ({ ...type })),
    teams: (initial.teams ?? []).map((team) => ({ ...team })),
    members: Object.fromEntries(Object.entries(initial.members ?? {}).map(([id, list]) => [id, [...list]])),
    associations: (initial.associations ?? []).map((association) => ({ ...association })),
    tasks: (initial.tasks ?? []).map((task) => ({ ...task })),
    forbidden: [...(initial.forbidden ?? [])],
  }
  const calls: TaskTypeCall[] = []
  let id = 1000
  const nextId = () => id++

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return answer(backend, nextId, method, url, body)
    }),
  )

  return { backend, calls }
}
