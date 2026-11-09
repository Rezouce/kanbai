import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake API of the sprint start steps (TASK 044 to 049), installed on top of the current global
 * fetch (install fakeAccountBackend and fakeBacklogBackend first, and share the backlog tasks
 * with this fake): the routes below are answered here, any other request is passed to the
 * previous fetch. Contracts: tests/Functional/SprintTeamSelection/SprintTeamOptionsApiTest.php,
 * SprintTaskSelection/SprintTaskSelectionApiTest.php, SprintPreparation/SprintPreparationApiTest.php,
 * SprintStartValidation/SprintStartValidationApiTest.php.
 *
 * - GET /api/sprints/team-options -> 200 [{id, name, member, hasActiveSprint}]: the active teams,
 *   the developer's teams first (served as given).
 * - The candidates of a team are its backlog tasks (by backlogPosition ASC) that are not Done
 *   and not in an active sprint. The selection from a bound (App\Domain\Sprint\SprintSelectionBound):
 *   from the top down to the bound (included), stopping before the first task not Ready for work.
 * - POST /api/teams/{id}/sprint-selection {"boundTaskId"} -> 200 {team, items: [task JSON]};
 *   422 {"error"} when the bound is not a candidate or nothing is selected; 409 {"error"} when
 *   the team has an active sprint; 404 {"error"} for an unknown team.
 * - POST /api/teams/{id}/sprint-preparation {"boundTaskId", "planned"?: [{taskId, storyPoints}],
 *   "confirmCapacityWarning"?} -> 200 {team, items: [{task, estimatedStoryPoints,
 *   plannedStoryPoints (entry if given, else the estimate), storyPointsRequired, violation}],
 *   totalPlannedStoryPoints, valid, capacity {averageDoneStoryPoints: null, deviation: null,
 *   warning: false, confirmed}, canContinue}; same errors as the selection.
 * - POST /api/teams/{id}/sprint-start-validation {"tasks": [{taskId, storyPoints}],
 *   "confirmMissingStoryPoints"?} -> 200 {team, items: [{task, estimatedStoryPoints,
 *   plannedStoryPoints, storyPointsRequired, readyForWork, missingStoryPoints, violation,
 *   plannedViolation}] (backlog order), missingStoryPoints {warning, taskIds, confirmed},
 *   excludedTaskIds, canStart}; 422 {"error"} for no task or a task not a candidate.
 * - POST /api/teams/{id}/sprints (TASK 100, same body as the validation) -> 201 started sprint.
 *
 * The estimate of a task is its storyPoints; storyPointsRequired comes from
 * `storyPointsRequired[taskId]` (false by default).
 */

type Json = Record<string, unknown>

export interface FakeSprintTeamOption {
  id: number
  name: string
  member: boolean
  hasActiveSprint: boolean
}

export interface FakeSprintStartBackend {
  teamOptions: FakeSprintTeamOption[]
  /** Team names by id (for the {team} of the responses). */
  teams: { id: number; name: string }[]
  /** Backlog task JSON by team id: share the object given to installBacklogBackend. */
  backlogs: Record<number, Json[]>
  /** Story points required by the (team, type) rule, by task id. */
  storyPointsRequired: Record<number, boolean>
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function candidates(backend: FakeSprintStartBackend, teamId: number): Json[] {
  return [...(backend.backlogs[teamId] ?? [])]
    .sort((a, b) => Number(a.backlogPosition) - Number(b.backlogPosition) || Number(a.id) - Number(b.id))
    .filter((task) => task.status !== 'done' && task.inActiveSprint !== true)
}

function selectUpTo(tasks: Json[], boundId: number): Json[] | null {
  if (!tasks.some((task) => Number(task.id) === boundId)) {
    return null
  }
  const selected: Json[] = []
  for (const task of tasks) {
    if (task.readyForWork !== true) {
      break
    }
    selected.push(task)
    if (Number(task.id) === boundId) {
      break
    }
  }
  return selected
}

function plannedViolation(planned: number | null, estimated: number | null, required: boolean): string | null {
  if (planned !== null && planned < 0) {
    return 'negative'
  }
  if (planned === null) {
    return required ? 'missing' : null
  }
  return planned > (estimated ?? 0) ? 'exceeds_estimate' : null
}

function estimate(task: Json): number | null {
  return typeof task.storyPoints === 'number' ? task.storyPoints : null
}

function answer(backend: FakeSprintStartBackend, method: string, path: string, body: Json): Response | null {
  if (path === '/api/sprints/team-options' && method === 'GET') {
    return jsonResponse(200, backend.teamOptions)
  }
  const match = /^\/api\/teams\/(\d+)\/(sprint-selection|sprint-preparation|sprint-start-validation|sprints)$/.exec(path)
  if (match === null || method !== 'POST') {
    return null
  }
  const teamId = Number(match[1])
  const team = backend.teams.find((t) => t.id === teamId)
  if (team === undefined) {
    return jsonResponse(404, { error: 'Team not found.' })
  }
  if (backend.teamOptions.some((option) => option.id === teamId && option.hasActiveSprint)) {
    return jsonResponse(409, { error: 'The team already has an active sprint.' })
  }
  const teamJson = { id: team.id, name: team.name, archived: false }
  const tasks = candidates(backend, teamId)
  const required = (task: Json): boolean => backend.storyPointsRequired[Number(task.id)] === true

  if (match[2] === 'sprint-selection' || match[2] === 'sprint-preparation') {
    if (typeof body.boundTaskId !== 'number') {
      return jsonResponse(422, { error: 'boundTaskId is required.' })
    }
    const selected = selectUpTo(tasks, body.boundTaskId)
    if (selected === null) {
      return jsonResponse(422, { error: 'The bound task is not in the backlog of the team.' })
    }
    if (selected.length === 0) {
      return jsonResponse(422, { error: 'No task selected: the first task of the backlog is not Ready for work.' })
    }
    if (match[2] === 'sprint-selection') {
      return jsonResponse(200, { team: teamJson, items: selected })
    }
    const entries = new Map<number, number | null>(
      ((body.planned as Array<{ taskId: number; storyPoints: number | null }> | undefined) ?? []).map((entry) => [
        entry.taskId,
        entry.storyPoints,
      ]),
    )
    const items = selected.map((task) => {
      const planned = entries.has(Number(task.id)) ? entries.get(Number(task.id))! : estimate(task)
      return {
        task,
        estimatedStoryPoints: estimate(task),
        plannedStoryPoints: planned,
        storyPointsRequired: required(task),
        violation: plannedViolation(planned, estimate(task), required(task)),
      }
    })
    const valid = items.every((item) => item.violation === null)
    return jsonResponse(200, {
      team: teamJson,
      items,
      totalPlannedStoryPoints: items.reduce((total, item) => total + (item.plannedStoryPoints ?? 0), 0),
      valid,
      capacity: {
        averageDoneStoryPoints: null,
        deviation: null,
        warning: false,
        confirmed: body.confirmCapacityWarning === true,
      },
      canContinue: valid,
    })
  }

  const entries = (body.tasks as Array<{ taskId: number; storyPoints: number | null }> | undefined) ?? []
  if (entries.length === 0) {
    return jsonResponse(422, { error: 'No task.' })
  }
  const planned = new Map(entries.map((entry) => [entry.taskId, entry.storyPoints]))
  if ([...planned.keys()].some((id) => !tasks.some((task) => Number(task.id) === id))) {
    return jsonResponse(422, { error: 'A task is not in the backlog of the team.' })
  }
  const items = tasks
    .filter((task) => planned.has(Number(task.id)))
    .map((task) => {
      const value = planned.get(Number(task.id)) ?? null
      const missing = estimate(task) === null || value === null
      const ready = task.readyForWork === true
      return {
        task,
        estimatedStoryPoints: estimate(task),
        plannedStoryPoints: value,
        storyPointsRequired: required(task),
        readyForWork: ready,
        missingStoryPoints: missing,
        violation: !ready ? 'not_ready_for_work' : required(task) && missing ? 'missing_required_story_points' : null,
        plannedViolation: plannedViolation(value, estimate(task), required(task)),
      }
    })
  const warned = items.filter((item) => !item.storyPointsRequired && item.missingStoryPoints)
  const confirmed = body.confirmMissingStoryPoints === true
  const canStart =
    items.every((item) => item.violation === null && item.plannedViolation === null) &&
    (warned.length === 0 || confirmed)

  if (match[2] === 'sprints') {
    if (!canStart) {
      return jsonResponse(422, { error: 'The sprint cannot start.' })
    }
    return jsonResponse(201, {
      id: 900,
      number: 1,
      name: `Sprint 1 - ${team.name}`,
      team: teamJson,
      startedAt: '2026-11-09T08:00:00.000+00:00',
      endedAt: null,
      taskIds: items.map((item) => Number((item.task as Json).id)),
    })
  }

  return jsonResponse(200, {
    team: teamJson,
    items,
    missingStoryPoints: {
      warning: warned.length > 0,
      taskIds: warned.map((item) => Number((item.task as Json).id)),
      confirmed,
    },
    excludedTaskIds: items.filter((item) => item.violation !== null).map((item) => Number((item.task as Json).id)),
    canStart,
  })
}

/**
 * Installs the fake sprint start API on top of the current global fetch. Returns the backend
 * state and the calls answered here (with their parsed body).
 */
export function installSprintStartBackend(overrides: Partial<FakeSprintStartBackend> = {}): {
  backend: FakeSprintStartBackend
  calls: RecordedCall[]
} {
  const backend: FakeSprintStartBackend = {
    teamOptions: [],
    teams: [],
    backlogs: {},
    storyPointsRequired: {},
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
      const body = typeof init?.body === 'string' ? (JSON.parse(init.body) as Json) : {}
      const response = answer(backend, method, path, body)
      if (response === null) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      calls.push({ method, url, body: method === 'GET' ? undefined : body })
      return response
    }),
  )

  return { backend, calls }
}
