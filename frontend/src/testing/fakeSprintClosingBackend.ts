import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'
import { closingViolations, commentRequired, revisedTotal, storyPointsModified } from './fakeSprintClosingRule'

/**
 * Fake API of the capacity history and of the sprint closing (TASK 047, 052, 053, 054), installed
 * on top of the current global fetch (install the account, backlog and sprint start fakes first):
 * the routes below are answered here, any other request is passed to the previous fetch.
 * Contracts: tests/Functional/SprintCapacityHistory/SprintCapacityHistoryApiTest.php,
 * SprintClosingPreparation/SprintClosingPreparationApiTest.php, SprintClosingComment/*,
 * SprintClosing/SprintClosingApiTest.php (rules: App\Domain\Sprint\SprintClosingRule, mirrored by
 * this fake in fakeSprintClosingRule.ts; TASK 175: the frontend has no copy of it).
 *
 * - GET /api/teams/{id}/sprint-capacity-history -> 200 {team, sprints: the four most recently
 *   closed sprints at most (most recent first), averageDoneStoryPoints (null without sprint)}.
 * - GET /api/teams/{id}/active-sprint/closing -> 200 {team, sprint {id, number, name}, items:
 *   [{task, plannedStoryPoints, initialTotalStoryPoints, addedAfterStart}]}; 409 {"error"} when
 *   the team has no active sprint.
 * - POST /api/teams/{id}/active-sprint/closing-validation {"tasks": [{taskId, doneStoryPoints,
 *   remainingStoryPoints, comment?}]} -> 200 {items: [... + doneStoryPoints, remainingStoryPoints,
 *   revisedTotalStoryPoints, storyPointsModified, comment, violations], canClose}; 409 without
 *   active sprint; 422 {"error"} for a task not in the sprint.
 * - POST /api/teams/{id}/active-sprint/closing (same body) -> 200 the closed sprint {id, number,
 *   name, team, startedAt, endedAt, taskIds}: the sprint is no longer active (it cannot be closed
 *   or reopened again) and becomes the first closed sprint of the capacity history; 422 {"error"}
 *   when canClose would be false; 409 without active sprint.
 */

type Json = Record<string, unknown>

export interface FakeActiveSprint {
  id: number
  number: number
  name: string
  startedAt: string
  /** Items of GET .../active-sprint/closing, in the order the tasks entered the sprint. */
  items: Array<{ task: Json; plannedStoryPoints: number | null; initialTotalStoryPoints: number | null; addedAfterStart: boolean }>
}

export interface FakeCapacitySprint {
  id: number
  number: number
  name: string
  startedAt: string
  endedAt: string
  doneStoryPoints: number
  notPlannedStoryPoints: number
}

export interface FakeSprintClosingBackend {
  teams: Array<{ id: number; name: string }>
  /** Active sprint by team id (null or absent: no active sprint). */
  activeSprints: Record<number, FakeActiveSprint | null>
  /** Closed sprints by team id, most recently closed first (all of them: the API keeps four). */
  closedSprints: Record<number, FakeCapacitySprint[]>
  /** End date given to the sprint closed by POST .../active-sprint/closing. */
  closedAt: string
  /**
   * TASK 175: values answered by closing-validation (and checked by the closing) for a task
   * instead of the computed ones (merged over them, whatever the entries; canClose follows the
   * merged violations), to prove that the screens show what the server says.
   */
  validationOverrides: Record<number, Partial<FakeClosingCheck>>
  /**
   * Team options of the sprint start fake (the same objects): a closing sets hasActiveSprint to false
   * for its team, as GET /api/sprints/team-options answers once the sprint is closed.
   */
  teamOptions?: Array<{ id: number; hasActiveSprint: boolean }>
}

/** The rule results of a closing-validation item (App\Service\Sprint\SprintClosingPreparation). */
export interface FakeClosingCheck {
  violations: string[]
  storyPointsModified: boolean
  revisedTotalStoryPoints: number | null
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

/** A capacity history sprint. */
export function capacitySprint(id: number, doneStoryPoints: number, notPlannedStoryPoints = 0, overrides: Partial<FakeCapacitySprint> = {}): FakeCapacitySprint {
  return {
    id,
    number: id,
    name: `Sprint ${id} - Équipe Alpha`,
    startedAt: '2026-10-13T08:00:00.000+00:00',
    endedAt: '2026-10-27T08:00:00.000+00:00',
    doneStoryPoints,
    notPlannedStoryPoints,
    ...overrides,
  }
}

type Entry = { taskId: number; doneStoryPoints: number | null; remainingStoryPoints: number | null; comment?: string | null }

function validate(
  sprint: FakeActiveSprint,
  body: Json,
  overrides: Record<number, Partial<FakeClosingCheck>> = {},
): { items: Array<Json & FakeClosingCheck>; canClose: boolean } | Response {
  const entries = new Map(((body.tasks as Entry[] | undefined) ?? []).map((entry) => [entry.taskId, entry]))
  if ([...entries.keys()].some((id) => !sprint.items.some((item) => Number(item.task.id) === id))) {
    return jsonResponse(422, { error: 'A task is not in the active sprint.' })
  }
  const items = sprint.items.map((item) => {
    const entry = entries.get(Number(item.task.id))
    const done = entry?.doneStoryPoints ?? null
    const remaining = entry?.remainingStoryPoints ?? null
    const comment = typeof entry?.comment === 'string' && entry.comment.trim() !== '' ? entry.comment.trim() : null
    const violations: string[] = closingViolations(item.task.status === 'done', done, remaining)
    if (commentRequired(item.initialTotalStoryPoints, done, remaining, comment, item.plannedStoryPoints, item.addedAfterStart === true || item.plannedStoryPoints === null)) {
      violations.push('comment_required')
    }
    return {
      ...item,
      doneStoryPoints: done,
      remainingStoryPoints: remaining,
      revisedTotalStoryPoints: revisedTotal(done, remaining),
      storyPointsModified: storyPointsModified(item.initialTotalStoryPoints, done, remaining, item.plannedStoryPoints),
      comment,
      violations,
      ...(overrides[Number(item.task.id)] ?? {}),
    }
  })
  return { items, canClose: items.every((item) => item.violations.length === 0) }
}

function answer(backend: FakeSprintClosingBackend, method: string, path: string, body: Json): Response | null {
  const match = /^\/api\/teams\/(\d+)\/(sprint-capacity-history|active-sprint\/closing|active-sprint\/closing-validation)$/.exec(path)
  if (match === null) {
    return null
  }
  const route = match[2]
  const expected = route === 'active-sprint/closing-validation' ? 'POST' : route === 'sprint-capacity-history' ? 'GET' : null
  if (expected !== null && method !== expected) {
    return null
  }
  const teamId = Number(match[1])
  const team = backend.teams.find((candidate) => candidate.id === teamId)
  if (team === undefined) {
    return jsonResponse(404, { error: 'Team not found.' })
  }
  const teamJson = { id: team.id, name: team.name, archived: false }

  if (route === 'sprint-capacity-history') {
    const sprints = (backend.closedSprints[teamId] ?? []).slice(0, 4)
    return jsonResponse(200, {
      team: teamJson,
      sprints,
      averageDoneStoryPoints: sprints.length === 0 ? null : sprints.reduce((total, s) => total + s.doneStoryPoints, 0) / sprints.length,
    })
  }

  const sprint = backend.activeSprints[teamId] ?? null
  if (sprint === null) {
    return jsonResponse(409, { error: 'The team has no active sprint.' })
  }

  if (route === 'active-sprint/closing' && method === 'GET') {
    return jsonResponse(200, { team: teamJson, sprint: { id: sprint.id, number: sprint.number, name: sprint.name }, items: sprint.items })
  }

  const validation = validate(sprint, body, backend.validationOverrides)
  if (!('canClose' in validation)) {
    return validation
  }
  if (route === 'active-sprint/closing-validation') {
    return jsonResponse(200, validation)
  }
  if (!validation.canClose) {
    return jsonResponse(422, { error: 'The sprint cannot be closed.' })
  }

  // Closed for good: no active sprint any more, the sprint enters the capacity history.
  backend.activeSprints[teamId] = null
  for (const option of backend.teamOptions ?? []) {
    if (option.id === teamId) {
      option.hasActiveSprint = false
    }
  }
  const done = (planned: boolean) =>
    validation.items
      .filter((item) => (item.addedAfterStart === true) !== planned)
      .reduce((total, item) => total + Number(item.doneStoryPoints ?? 0), 0)
  backend.closedSprints[teamId] = [
    {
      id: sprint.id,
      number: sprint.number,
      name: sprint.name,
      startedAt: sprint.startedAt,
      endedAt: backend.closedAt,
      doneStoryPoints: done(true),
      notPlannedStoryPoints: done(false),
    },
    ...(backend.closedSprints[teamId] ?? []),
  ]
  return jsonResponse(200, {
    id: sprint.id,
    number: sprint.number,
    name: sprint.name,
    team: teamJson,
    startedAt: sprint.startedAt,
    endedAt: backend.closedAt,
    taskIds: sprint.items.map((item) => Number(item.task.id)),
  })
}

/**
 * Installs the fake capacity history and sprint closing API on top of the current global fetch.
 * Returns the backend state (mutated by the closing) and the calls answered here (parsed body).
 */
export function installSprintClosingBackend(overrides: Partial<FakeSprintClosingBackend> = {}): {
  backend: FakeSprintClosingBackend
  calls: RecordedCall[]
} {
  const backend: FakeSprintClosingBackend = {
    teams: [],
    activeSprints: {},
    closedSprints: {},
    closedAt: '2026-11-09T17:30:00.000+00:00',
    validationOverrides: {},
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
      const body = typeof init?.body === 'string' && init.body !== '' ? (JSON.parse(init.body) as Json) : {}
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
