import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'
import type { FakeTaskBackend } from './fakeTaskBackend'
import type { FakeTaskCreationBackend } from './fakeTaskCreationBackend'

/**
 * Fake team change API (TASK 032 contract, see tests/Functional/TaskTeamChange/TaskTeamChangeApiTest.php),
 * installed on top of installTaskBackend (task details) and installTaskCreationBackend (teams,
 * types, associations and backlogs, GET /api/teams/{id}/task-types and /backlog). Only
 * POST /api/tasks/{id}/team is answered here, any other request is passed to the previous fetch.
 *
 * POST /api/tasks/{id}/team {"teamId": int, "typeId"?: int|null}:
 * - 404 {"error": "Task not found."}: unknown task;
 * - 409 {"error"}: the task takes part in an active sprint (`activeSprintTaskIds`);
 * - 422 {"error"}: unknown / archived / current team; typeId missing or null while the current type
 *   is not associated with the new team; unknown type or type not associated with the new team;
 * - 200 the task JSON (the detail without its detail-only keys): team (and type when given)
 *   changed, project and assignees unchanged, backlogPosition = minimum position of the new team
 *   backlog - 1 (0 when empty), i.e. first. The task details and the backlogs are updated: the task
 *   leaves the backlog of its old team and is first in the backlog of the new one.
 */

type Json = Record<string, unknown>

export interface FakeTaskTeamChangeBackend {
  /** Ids of the tasks that take part in an active sprint: their team change is refused (409). */
  activeSprintTaskIds: number[]
}

const DETAIL_ONLY_KEYS = ['approvals', 'comments', 'attachments', 'blockages', 'actions']

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

export function installTaskTeamChangeBackend(
  tasks: FakeTaskBackend,
  creation: FakeTaskCreationBackend,
  overrides: Partial<FakeTaskTeamChangeBackend> = {},
): { backend: FakeTaskTeamChangeBackend; calls: RecordedCall[] } {
  const backend: FakeTaskTeamChangeBackend = { activeSprintTaskIds: [], ...overrides }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  function change(id: number, body: unknown): Response {
    const detail = tasks.details[id]
    if (detail === undefined) {
      return jsonResponse(404, { error: 'Task not found.' })
    }
    const payload = (body ?? {}) as Json
    if (typeof payload.teamId !== 'number') {
      return jsonResponse(422, { error: 'teamId: This value should be of type int.' })
    }
    if (backend.activeSprintTaskIds.includes(id)) {
      return jsonResponse(409, { error: `Task "${String(detail.title)}" is in an active sprint: it is locked until the sprint is closed.` })
    }
    const currentTeam = detail.team as { id: number; name: string }
    const currentType = detail.type as { id: number; name: string }
    const team = creation.teams.find((t) => t.id === payload.teamId)
    if (team === undefined) {
      return jsonResponse(422, { error: `Team ${String(payload.teamId)} not found.` })
    }
    if (team.id === currentTeam.id) {
      return jsonResponse(422, { error: `The task already belongs to team "${team.name}".` })
    }
    if (team.archived) {
      return jsonResponse(422, { error: `Team "${team.name}" is archived: tasks cannot be moved to it.` })
    }
    const associated = creation.associations[team.id] ?? []
    let type = currentType
    if (payload.typeId === undefined || payload.typeId === null) {
      if (!associated.includes(currentType.id)) {
        return jsonResponse(422, {
          error: `Task type "${currentType.name}" is not associated with team "${team.name}": choose a type of the new team.`,
        })
      }
    } else {
      const found = creation.types.find((t) => t.id === payload.typeId)
      if (found === undefined) {
        return jsonResponse(422, { error: `Task type ${String(payload.typeId)} not found.` })
      }
      if (!associated.includes(found.id)) {
        return jsonResponse(422, { error: `Task type "${found.name}" is not associated with team "${team.name}".` })
      }
      type = { id: found.id, name: found.name }
    }

    const oldBacklog = creation.backlogs[currentTeam.id] ?? []
    creation.backlogs[currentTeam.id] = oldBacklog.filter((task) => task.id !== id)
    const newBacklog = (creation.backlogs[team.id] ??= [])
    const minimum = newBacklog.reduce((min, task) => Math.min(min, Number(task.backlogPosition)), Infinity)
    const position = newBacklog.length === 0 ? 0 : minimum - 1

    detail.team = { id: team.id, name: team.name }
    detail.type = { ...type }
    detail.backlogPosition = position
    detail.updatedAt = '2026-11-06T11:00:00.000+00:00'
    const view = Object.fromEntries(Object.entries(detail).filter(([key]) => !DETAIL_ONLY_KEYS.includes(key)))
    newBacklog.push({ ...view, inActiveSprint: false })

    return jsonResponse(200, view)
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      const match = /^\/api\/tasks\/(\d+)\/team$/.exec(path)
      if (match === null || method !== 'POST') {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return change(Number(match[1]), body)
    }),
  )

  return { backend, calls }
}
