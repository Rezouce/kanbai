import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake API of the team backlog screen (TASK 092), installed on top of the current global fetch
 * (install installAccountBackend first): GET /api/teams/{id}/backlog is answered here, any other
 * request is passed to the previous fetch. Contract: tests/Functional/Backlog/BacklogApiTest.php
 * (src/Service/Task/Backlog.php):
 *
 * - GET /api/teams/{id}/backlog[?includeDone=&includeInActiveSprint=&project=&type=&assignee=
 *   &team=&status=] -> 200 {team: {id, name}, items: [task JSON + inActiveSprint]} ordered by
 *   backlogPosition ASC (first = top of the backlog, highest priority);
 *   - Done tasks are left out unless includeDone=true;
 *   - tasks in an active sprint are left out unless includeInActiveSprint=true;
 *   - the filters (repeated parameters, values ORed, filters ANDed) only remove tasks, the order
 *     is never changed;
 *   - 404 {"error"} for an unknown team.
 * - PUT /api/tasks/{id}/backlog-position (TASK 036/093) with exactly one of {"position": "top" |
 *   "bottom"}, {"beforeTaskId"}, {"afterTaskId"} -> 200 {items: [{id, backlogPosition}]} (the whole
 *   team backlog, hidden tasks included, ordered ASC), like src/Service/Task/BacklogReordering.php:
 *   - only the moved task gets a new position (top = min - 1, bottom = max + 1, before / after =
 *     a free integer between its new neighbours); every other task, hidden ones and tasks in an
 *     active sprint included, keeps its position;
 *   - 409 {"error"} when the moved task is in an active sprint, or when there is no free integer
 *     between the new neighbours (the fake does not shift other tasks: give the tests gaps);
 *   - 404 {"error"} for an unknown task, 422 {"error"} for an unknown reference or another team.
 */

type Json = Record<string, unknown>

export interface FakeBacklogTeam {
  id: number
  name: string
}

export interface FakeBacklogBackend {
  teams: FakeBacklogTeam[]
  /** Backlog task JSON by team id (any order, served sorted by backlogPosition). */
  backlogs: Record<number, Json[]>
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function ids(values: string[]): number[] {
  return values.map(Number)
}

function matches(task: Json, query: URLSearchParams): boolean {
  const projects = ids(query.getAll('project'))
  const types = ids(query.getAll('type'))
  const assignees = ids(query.getAll('assignee'))
  const teams = ids(query.getAll('team'))
  const statuses = query.getAll('status')
  const ref = (key: string): number => Number((task[key] as { id: number }).id)
  const taskAssignees = (task.assignees as Array<{ id: number }>).map((a) => a.id)

  return (
    (projects.length === 0 || projects.includes(ref('project'))) &&
    (types.length === 0 || types.includes(ref('type'))) &&
    (assignees.length === 0 || assignees.some((id) => taskAssignees.includes(id))) &&
    (teams.length === 0 || teams.includes(ref('team'))) &&
    (statuses.length === 0 || statuses.includes(String(task.status)))
  )
}

function backlogOrder(tasks: Json[]): Json[] {
  return [...tasks].sort(
    (a, b) => Number(a.backlogPosition) - Number(b.backlogPosition) || Number(a.id) - Number(b.id),
  )
}

function move(backend: FakeBacklogBackend, taskId: number, body: Json): Response {
  const teamId = Object.keys(backend.backlogs)
    .map(Number)
    .find((id) => backend.backlogs[id].some((task) => Number(task.id) === taskId))
  if (teamId === undefined) {
    return jsonResponse(404, { error: 'Task not found.' })
  }
  const tasks = backend.backlogs[teamId]
  const moved = tasks.find((task) => Number(task.id) === taskId)!
  if (moved.inActiveSprint === true) {
    return jsonResponse(409, { error: 'The task is in an active sprint and cannot be reordered.' })
  }
  const others = backlogOrder(tasks.filter((task) => task !== moved))
  const positions = others.map((task) => Number(task.backlogPosition))
  let position: number
  if (body.position === 'top' || body.position === 'bottom') {
    if (others.length === 0) {
      position = Number(moved.backlogPosition)
    } else if (body.position === 'top') {
      position = Math.min(Number(moved.backlogPosition) + 1, ...positions) - 1
    } else {
      position = Math.max(Number(moved.backlogPosition) - 1, ...positions) + 1
    }
  } else {
    const referenceId = Number(body.beforeTaskId ?? body.afterTaskId)
    const index = others.findIndex((task) => Number(task.id) === referenceId)
    if (index === -1) {
      return jsonResponse(422, { error: 'Invalid reference task.' })
    }
    const insertAt = body.beforeTaskId !== undefined ? index : index + 1
    const previous = insertAt > 0 ? positions[insertAt - 1] : undefined
    const next = insertAt < positions.length ? positions[insertAt] : undefined
    if (previous === undefined) {
      position = next! - 1
    } else if (next === undefined) {
      position = previous + 1
    } else if (next - previous >= 2) {
      position = previous + Math.floor((next - previous) / 2)
    } else {
      return jsonResponse(409, { error: 'No room next to a task in an active sprint.' })
    }
  }
  moved.backlogPosition = position

  return jsonResponse(200, {
    items: backlogOrder(tasks).map((task) => ({ id: task.id, backlogPosition: task.backlogPosition })),
  })
}

function answer(backend: FakeBacklogBackend, teamId: number, query: URLSearchParams): Response {
  const team = backend.teams.find((t) => t.id === teamId)
  if (team === undefined) {
    return jsonResponse(404, { error: 'Team not found.' })
  }
  const includeDone = query.get('includeDone') === 'true'
  const includeInActiveSprint = query.get('includeInActiveSprint') === 'true'
  const items = [...(backend.backlogs[team.id] ?? [])]
    .sort((a, b) => Number(a.backlogPosition) - Number(b.backlogPosition))
    .filter((task) => includeDone || task.status !== 'done')
    .filter((task) => includeInActiveSprint || task.inActiveSprint !== true)
    .filter((task) => matches(task, query))

  return jsonResponse(200, { team: { id: team.id, name: team.name }, items })
}

/**
 * Installs the fake backlog API on top of the current global fetch. Returns the backend state
 * (mutated by the moves) and the backlog calls answered here only (GET backlog, PUT
 * backlog-position with its parsed body).
 */
export function installBacklogBackend(overrides: Partial<FakeBacklogBackend> = {}): {
  backend: FakeBacklogBackend
  calls: RecordedCall[]
} {
  const backend: FakeBacklogBackend = { teams: [], backlogs: {}, ...overrides }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const [path, search = ''] = url.split('?')
      const method = (init?.method ?? 'GET').toUpperCase()
      const reorder = /^\/api\/tasks\/(\d+)\/backlog-position$/.exec(path)
      if (reorder !== null && method === 'PUT') {
        const body = typeof init?.body === 'string' ? (JSON.parse(init.body) as Json) : {}
        calls.push({ method, url, body })
        return move(backend, Number(reorder[1]), body)
      }
      const backlog = /^\/api\/teams\/(\d+)\/backlog$/.exec(path)
      if (backlog === null || method !== 'GET') {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      calls.push({ method, url, body: undefined })
      return answer(backend, Number(backlog[1]), new URLSearchParams(search))
    }),
  )

  return { backend, calls }
}
