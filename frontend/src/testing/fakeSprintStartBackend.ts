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
 *   the developer's teams first (served as given). The options flagged `archived` (fake only, not
 *   served) are listed only with ?includeArchived=1 (TASK 184).
 * - The candidates of a team are its backlog tasks (by backlogPosition ASC) that are not Done
 *   and not in an active sprint. The selection from a bound (App\Domain\Sprint\SprintSelectionBound):
 *   from the top down to the bound (included), stopping before the first task not Ready for work.
 * - POST /api/teams/{id}/sprint-selection {"boundTaskId"} -> 200 {team, items: [task JSON]};
 *   422 {"error"} when the bound is not a candidate, is not Ready for work (TASK 121) or nothing is selected; 409 {"error"} when
 *   the team has an active sprint; 404 {"error"} for an unknown team.
 * - POST /api/teams/{id}/sprint-preparation {"boundTaskId", "planned"?: [{taskId, storyPoints}],
 *   "confirmCapacityWarning"?} -> 200 {team, items: [{task, estimatedStoryPoints,
 *   plannedStoryPoints (entry if given, else the estimate), storyPointsRequired, violation}],
 *   totalPlannedStoryPoints, valid, capacity {averageDoneStoryPoints, deviation,
 *   deviationPercent, thresholdPercent, warning, confirmed}, canContinue}; same errors as the
 *   selection. The average is `averageDoneStoryPoints[teamId]` (null by default = no closed
 *   sprint); deviation = abs(total - average) / average (null without average or with a zero
 *   average); deviationPercent = round(deviation * 100) (null without deviation);
 *   thresholdPercent = 10; warning = deviation strictly above the threshold; canContinue = valid
 *   and (no warning or confirmed). TASK 138: this fake stands for the server, the only place
 *   computing these values (the frontend only displays them); `capacityOverrides[teamId]` (if
 *   set) replaces the computed values of the team, to prove that the screens show what the
 *   server says.
 * - GET /api/teams/{id}/sprint-capacity-history -> 200 {team, sprints, averageDoneStoryPoints}
 *   (same average; sprints = `capacityHistory[teamId]`, the closed sprints most recently closed
 *   first, [] by default. TASK 111: the next generated name is "Sprint <max number + 1> - <team>").
 * - POST /api/teams/{id}/sprint-start-validation {"tasks": [{taskId, storyPoints}],
 *   "confirmMissingStoryPoints"?} -> 200 {team, items: [{task, estimatedStoryPoints,
 *   plannedStoryPoints, storyPointsRequired, readyForWork, missingStoryPoints, violation,
 *   plannedViolation}] (backlog order), missingStoryPoints {warning, taskIds, confirmed},
 *   excludedTaskIds (missing required story points, TASK 163), refusedTaskIds (not ready for work),
 *   canStart, capacity {plannedStoryPoints, averageDoneStoryPoints, deviation,
 *   deviationPercent, thresholdPercent, warning}} (TASK 138: the capacity check of the planned
 *   total of the kept tasks, null = 0, same computation and overrides as the preparation, without "confirmed");
 *   422 {"error"} for no task or a task not a candidate.
 * - POST /api/teams/{id}/sprints (TASK 100, same body as the validation + "confirmCapacityWarning"?)
 *   -> 201 {id, number, name: "Sprint <number> - <team name>", team, startedAt, endedAt: null,
 *   taskIds (kept tasks), excludedTaskIds}; 422 {"error"} when the validation refuses the start or when the planned total
 *   triggers the capacity warning (overrides included) without confirmCapacityWarning: true (like
 *   src/Service/Sprint/SprintStart.php). `startFailure` (if set) is answered instead, with its `code` if any (TASK 186: 409 `sprint_selection_changed`). On success
 *   the team gets an active sprint (its team option hasActiveSprint = true) and its tasks are
 *   marked inActiveSprint (shared backlog objects: the backlog fake then hides them); the number
 *   is `nextSprintNumber[teamId]` (1 by default), then incremented.
 * - POST /api/teams/{id}/active-sprint/tasks {"taskId"} (TASK 051/100) -> 201 {sprintId, taskId,
 *   addedAfterStart: true, expectedStatus: "not_planned", status} and the task is marked
 *   inActiveSprint; 409 {"error"} when the team has no active sprint (hasActiveSprint false);
 *   422 {"error"} when the task is not in the team backlog (or Done, or already in the active
 *   sprint); 422 {"error", "violation"} when it is blocked ("blocked"), not Ready for work
 *   ("not_ready_for_work") or refused by `additionRefusals[taskId]` (server-side type/team rules).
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
  /** Archived team (fake only): listed only with ?includeArchived=1, the flag itself is not served. */
  archived?: boolean
}

export interface FakeSprintStartBackend {
  teamOptions: FakeSprintTeamOption[]
  /** Team names by id (for the {team} of the responses). */
  teams: { id: number; name: string }[]
  /** Backlog task JSON by team id: share the object given to installBacklogBackend. */
  backlogs: Record<number, Json[]>
  /** Story points required by the (team, type) rule, by task id. */
  storyPointsRequired: Record<number, boolean>
  /** Average capacity of the four last closed sprints, by team id (absent = null). */
  averageDoneStoryPoints: Record<number, number | null>
  /** Closed sprints of the capacity history (SprintCapacity JSON), by team id (absent = []). */
  capacityHistory: Record<number, Json[]>
  /** Number of the next sprint started, by team id (absent = 1). */
  nextSprintNumber: Record<number, number>
  /** Answer of POST /api/teams/{id}/sprints instead of the normal behaviour (e.g. a concurrent 409). */
  startFailure: { status: number; error: string; code?: string } | null
  /** Server-side refusals of POST /api/teams/{id}/active-sprint/tasks, by task id. */
  additionRefusals: Record<number, { error: string; violation: string }>
  /**
   * TASK 138: capacity values answered for a team instead of the computed ones (merged over them,
   * whatever the planned total), e.g. a warning the frontend could never have computed itself.
   */
  capacityOverrides: Record<number, Partial<FakeCapacityCheck>>
  /**
   * TASK 175: ids of the tasks answered by POST sprint-selection / sprint-preparation for a bound
   * (by bound task id) instead of the computed selection (no other check), e.g. a selection the
   * frontend could never have computed itself.
   */
  selectionOverrides: Record<number, number[]>
  /** TASK 175: violation answered by sprint-preparation for a task instead of the computed one (valid follows). */
  plannedViolationOverrides: Record<number, string | null>
  /** TASK 175: totalPlannedStoryPoints answered by sprint-preparation for a team instead of the computed one. */
  plannedTotalOverrides: Record<number, number>
}

/** The capacity check of the server (src/Service/Sprint/SprintCapacityCheck.php). */
export interface FakeCapacityCheck {
  averageDoneStoryPoints: number | null
  deviation: number | null
  deviationPercent: number | null
  thresholdPercent: number
  warning: boolean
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

const FAKE_THRESHOLD_PERCENT = 10

function capacityCheck(backend: FakeSprintStartBackend, teamId: number, total: number): FakeCapacityCheck {
  const average = backend.averageDoneStoryPoints[teamId] ?? null
  const deviation = average === null || average === 0 ? null : Math.abs(total - average) / average
  return {
    averageDoneStoryPoints: average,
    deviation,
    deviationPercent: deviation === null ? null : Math.round(deviation * 100),
    thresholdPercent: FAKE_THRESHOLD_PERCENT,
    warning: deviation !== null && deviation * 100 > FAKE_THRESHOLD_PERCENT,
    ...(backend.capacityOverrides[teamId] ?? {}),
  }
}

function capacity(backend: FakeSprintStartBackend, teamId: number, total: number, confirmed: boolean) {
  return { ...capacityCheck(backend, teamId, total), confirmed }
}

function hasActiveSprint(backend: FakeSprintStartBackend, teamId: number): boolean {
  return backend.teamOptions.some((option) => option.id === teamId && option.hasActiveSprint)
}

function addToActiveSprint(backend: FakeSprintStartBackend, teamId: number, body: Json): Response {
  if (!hasActiveSprint(backend, teamId)) {
    return jsonResponse(409, { error: 'The team has no active sprint.' })
  }
  const task = (backend.backlogs[teamId] ?? []).find((t) => Number(t.id) === Number(body.taskId))
  if (task === undefined || task.status === 'done' || task.inActiveSprint === true) {
    return jsonResponse(422, { error: 'The task is not in the backlog of the team.' })
  }
  if (task.blocked === true) {
    return jsonResponse(422, { error: 'A blocked task cannot be added to the sprint.', violation: 'blocked' })
  }
  if (task.readyForWork !== true) {
    return jsonResponse(422, { error: 'The task is not Ready for work.', violation: 'not_ready_for_work' })
  }
  const refusal = backend.additionRefusals[Number(task.id)]
  if (refusal !== undefined) {
    return jsonResponse(422, refusal)
  }
  task.inActiveSprint = true
  return jsonResponse(201, {
    sprintId: 900 + teamId,
    taskId: Number(task.id),
    addedAfterStart: true,
    expectedStatus: 'not_planned',
    status: task.status,
  })
}

function answer(backend: FakeSprintStartBackend, method: string, path: string, body: Json, query = ''): Response | null {
  if (path === '/api/sprints/team-options' && method === 'GET') {
    const includeArchived = new URLSearchParams(query).get('includeArchived') === '1'
    return jsonResponse(
      200,
      backend.teamOptions
        .filter((option) => includeArchived || option.archived !== true)
        .map(({ id, name, member, hasActiveSprint }) => ({ id, name, member, hasActiveSprint })),
    )
  }
  const history = /^\/api\/teams\/(\d+)\/sprint-capacity-history$/.exec(path)
  if (history !== null && method === 'GET') {
    const team = backend.teams.find((t) => t.id === Number(history[1]))
    if (team === undefined) {
      return jsonResponse(404, { error: 'Team not found.' })
    }
    return jsonResponse(200, {
      team: { id: team.id, name: team.name, archived: false },
      sprints: backend.capacityHistory[team.id] ?? [],
      averageDoneStoryPoints: backend.averageDoneStoryPoints[team.id] ?? null,
    })
  }
  const addition = /^\/api\/teams\/(\d+)\/active-sprint\/tasks$/.exec(path)
  if (addition !== null && method === 'POST') {
    if (!backend.teams.some((t) => t.id === Number(addition[1]))) {
      return jsonResponse(404, { error: 'Team not found.' })
    }
    return addToActiveSprint(backend, Number(addition[1]), body)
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
  if (match[2] === 'sprints' && backend.startFailure !== null) {
    return jsonResponse(backend.startFailure.status, {
      error: backend.startFailure.error,
      ...(backend.startFailure.code !== undefined ? { code: backend.startFailure.code } : {}),
    })
  }
  if (hasActiveSprint(backend, teamId)) {
    return jsonResponse(409, { error: 'The team already has an active sprint.' })
  }
  const teamJson = { id: team.id, name: team.name, archived: false }
  const tasks = candidates(backend, teamId)
  const required = (task: Json): boolean => backend.storyPointsRequired[Number(task.id)] === true

  if (match[2] === 'sprint-selection' || match[2] === 'sprint-preparation') {
    if (typeof body.boundTaskId !== 'number') {
      return jsonResponse(422, { error: 'boundTaskId is required.' })
    }
    const override = backend.selectionOverrides[body.boundTaskId]
    const selected =
      override !== undefined
        ? override.map((id) => tasks.find((task) => Number(task.id) === id)!)
        : selectUpTo(tasks, body.boundTaskId)
    if (selected === null) {
      return jsonResponse(422, { error: 'The bound task is not in the backlog of the team.' })
    }
    const bound = tasks.find((task) => Number(task.id) === body.boundTaskId)
    if (override === undefined && bound?.readyForWork !== true) {
      return jsonResponse(422, {
        error: `Task ${body.boundTaskId} is not Ready for work: it cannot bound the sprint selection.`,
      })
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
        violation:
          Number(task.id) in backend.plannedViolationOverrides
            ? backend.plannedViolationOverrides[Number(task.id)]
            : plannedViolation(planned, estimate(task), required(task)),
      }
    })
    const valid = items.every((item) => item.violation === null)
    const total = backend.plannedTotalOverrides[teamId] ?? items.reduce((sum, item) => sum + (item.plannedStoryPoints ?? 0), 0)
    const check = capacity(backend, teamId, total, body.confirmCapacityWarning === true)
    return jsonResponse(200, {
      team: teamJson,
      items,
      totalPlannedStoryPoints: total,
      valid,
      capacity: check,
      canContinue: valid && (!check.warning || check.confirmed),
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
  // TASK 163: missing_required_story_points tasks are excluded, not_ready_for_work ones refuse the start.
  const excludedItems = items.filter((item) => item.violation === 'missing_required_story_points')
  const refusedItems = items.filter((item) => item.violation === 'not_ready_for_work')
  const keptItems = items.filter((item) => item.violation !== 'missing_required_story_points')
  const canStart =
    refusedItems.length === 0 &&
    keptItems.length > 0 &&
    keptItems.every((item) => item.plannedViolation === null) &&
    (warned.length === 0 || confirmed)

  if (match[2] === 'sprints') {
    if (!canStart) {
      return jsonResponse(422, { error: 'The sprint cannot start.' })
    }
    const total = keptItems.reduce((sum, item) => sum + (item.plannedStoryPoints ?? 0), 0)
    if (capacity(backend, teamId, total, false).warning && body.confirmCapacityWarning !== true) {
      return jsonResponse(422, { error: 'The capacity warning must be confirmed.' })
    }
    const number = backend.nextSprintNumber[teamId] ?? 1
    backend.nextSprintNumber[teamId] = number + 1
    for (const option of backend.teamOptions) {
      if (option.id === teamId) {
        option.hasActiveSprint = true
      }
    }
    for (const item of keptItems) {
      ;(item.task as Json).inActiveSprint = true
    }
    return jsonResponse(201, {
      id: 900 + teamId,
      number,
      name: `Sprint ${number} - ${team.name}`,
      team: teamJson,
      startedAt: '2026-11-09T08:00:00.000+00:00',
      endedAt: null,
      taskIds: keptItems.map((item) => Number((item.task as Json).id)),
      excludedTaskIds: excludedItems.map((item) => Number((item.task as Json).id)),
    })
  }

  const plannedTotal = keptItems.reduce((sum, item) => sum + (item.plannedStoryPoints ?? 0), 0)
  return jsonResponse(200, {
    team: teamJson,
    items,
    missingStoryPoints: {
      warning: warned.length > 0,
      taskIds: warned.map((item) => Number((item.task as Json).id)),
      confirmed,
    },
    excludedTaskIds: excludedItems.map((item) => Number((item.task as Json).id)),
    refusedTaskIds: refusedItems.map((item) => Number((item.task as Json).id)),
    canStart,
    capacity: { plannedStoryPoints: plannedTotal, ...capacityCheck(backend, teamId, plannedTotal) },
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
    averageDoneStoryPoints: {},
    capacityHistory: {},
    nextSprintNumber: {},
    startFailure: null,
    additionRefusals: {},
    capacityOverrides: {},
    selectionOverrides: {},
    plannedViolationOverrides: {},
    plannedTotalOverrides: {},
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
      const response = answer(backend, method, path, body, url.split('?')[1] ?? '')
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
