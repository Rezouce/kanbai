import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake closed sprints API (TASK 055 contract, see
 * tests/Functional/ClosedSprintConsultation/ClosedSprintConsultationApiTest.php), installed on top
 * of the current global fetch (install the account backend first when the whole app is mounted):
 *
 * - GET /api/teams/{id}/closed-sprints -> 200 {team, sprints [{id, number, name, startedAt,
 *   endedAt}]} (most recently closed first, as given) | 404 {"error": "Team not found."};
 *   `listFailures[teamId]` answers that status with {"error"} instead;
 * - GET /api/sprints/{id} -> 200 the closed sprint JSON (items: {task, atClosing: {title, project,
 *   assignees} frozen at the closing, archive, occurrence, closingComment}; TASK 193) | 404 {"error": "Sprint not found."} |
 *   409 {"error"} for an id listed in `activeSprintIds`;
 * - GET /api/sprints/{id}/meeting-report -> 200 `meetingReports[id]` (TASK 058/104) | 404 | 409
 *   (same rules as GET /api/sprints/{id}) | 422 {"error"} for an invalid filter value (an id that
 *   is not a positive integer, an unknown status; TASK 158); the query string (filters) is kept in
 *   the recorded url;
 * - any other method on /api/sprints/{id}(/meeting-report) -> 405 {"error": "Method not allowed."} (nothing reopens
 *   a sprint);
 * - any other request is passed to the previous fetch.
 */

type Json = Record<string, unknown>

export interface FakeClosedSprintBackend {
  /** Teams known by the API: {id, name, archived}. */
  teams: Array<{ id: number; name: string; archived: boolean }>
  /** Closed sprint summaries by team id, in the API order (most recently closed first). */
  lists: Record<number, Json[]>
  /** Closed sprint detail JSON (GET /api/sprints/{id}) by sprint id. */
  sprints: Record<number, Json>
  /** Meeting report JSON (GET /api/sprints/{id}/meeting-report) by sprint id (TASK 104). */
  meetingReports: Record<number, Json>
  /** Sprint ids still active (GET /api/sprints/{id} -> 409). */
  activeSprintIds: number[]
  /** Forced failure of GET /api/teams/{id}/closed-sprints by team id. */
  listFailures: Record<number, { status: number; error: string }>
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

export const doc = (text: string): Json => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

/** A closed sprint summary of GET /api/teams/{id}/closed-sprints. */
export function closedSprintSummary(id: number, overrides: Json = {}): Json {
  return {
    id,
    number: id,
    name: `Sprint ${id}`,
    startedAt: '2026-10-13T08:00:00.000+00:00',
    endedAt: '2026-10-27T08:00:00.000+00:00',
    ...overrides,
  }
}

/** A task JSON (TaskView) as embedded in the items of GET /api/sprints/{id}. */
export function sprintTask(id: number, overrides: Json = {}): Json {
  return {
    id,
    title: `Task ${id}`,
    description: null,
    dod: null,
    project: { id: 30, name: 'Kanbai project' },
    team: { id: 1, name: 'Équipe Alpha' },
    type: { id: 50, name: 'Feature' },
    storyPoints: 8,
    status: 'in_progress',
    backlogPosition: 0,
    blocked: false,
    readyForWork: true,
    approvalCount: 2,
    requiredApprovals: 2,
    creator: { id: 1, name: 'Alice', avatar: null },
    assignees: [],
    createdAt: '2026-10-01T08:00:00.000+00:00',
    updatedAt: '2026-10-28T08:00:00.000+00:00',
    ...overrides,
  }
}

/** An item of GET /api/sprints/{id}: the task, its archive, its occurrence and closing comment. */
export function closedSprintItem(taskId: number, overrides: { task?: Json; atClosing?: Json; archive?: Json | null; occurrence?: Json; closingComment?: Json | null } = {}): Json {
  const task = sprintTask(taskId, overrides.task ?? {})
  return {
    task,
    atClosing: { title: task.title, project: task.project, assignees: task.assignees, ...(overrides.atClosing ?? {}) },
    archive: overrides.archive ?? null,
    occurrence: {
      id: taskId * 10,
      addedAfterStart: false,
      addedAt: '2026-10-13T08:00:00.000+00:00',
      statusAtStart: 'todo',
      statusAtEnd: 'in_progress',
      plannedStoryPoints: 3,
      initialTotalStoryPoints: 5,
      expectedStatus: 'in_progress',
      typeAtEntry: { id: 50, name: 'Feature' },
      doneStoryPoints: 2,
      revisedRemainingStoryPoints: 4,
      revisedTotalStoryPoints: 6,
      ...(overrides.occurrence ?? {}),
    },
    closingComment: overrides.closingComment ?? null,
  }
}

/** A closing comment JSON (task comment, TipTap content). */
export function closingComment(id: number, text: string): Json {
  return {
    id,
    content: doc(text),
    author: { id: 1, name: 'Alice', avatar: null },
    createdAt: '2026-10-27T08:00:00.000+00:00',
    updatedAt: null,
    attachments: [],
  }
}

/** A closed sprint detail JSON (GET /api/sprints/{id}). */
export function closedSprintDetail(id: number, items: Json[], overrides: Json = {}): Json {
  return {
    id,
    number: id,
    name: `Sprint ${id}`,
    team: { id: 1, name: 'Équipe Alpha', archived: false },
    startedAt: '2026-10-13T08:00:00.000+00:00',
    endedAt: '2026-10-27T08:00:00.000+00:00',
    items,
    ...overrides,
  }
}

/** A row of GET /api/sprints/{id}/meeting-report (TASK 058; statusAtStart contract of TASK 104). */
export function meetingRow(id: number, overrides: Json = {}): Json {
  return {
    id,
    project: { id: 30, name: 'Kanbai project' },
    title: `Task ${id}`,
    type: { id: 50, name: 'Feature' },
    assignees: [],
    addedAfterStart: false,
    statusAtStart: 'todo',
    statusAtEnd: 'in_progress',
    expectedStatus: 'in_progress',
    storyPoints: { planned: 3, initialTotal: 5, done: 2, revisedRemaining: 4, revisedTotal: 6 },
    comments: [],
    ...overrides,
  }
}

/** A meeting report JSON (GET /api/sprints/{id}/meeting-report). */
export function meetingReport(id: number, rows: Json[], sprintOverrides: Json = {}): Json {
  return {
    sprint: {
      id,
      number: id,
      name: `Sprint ${id}`,
      team: { id: 1, name: 'Équipe Alpha', archived: false },
      startedAt: '2026-10-13T08:00:00.000+00:00',
      endedAt: '2026-10-27T08:00:00.000+00:00',
      ...sprintOverrides,
    },
    rows,
  }
}

/**
 * Installs the fake closed sprints API on top of the current global fetch. Returns the backend
 * state and the closed sprint calls only.
 */
export function installClosedSprintBackend(overrides: Partial<FakeClosedSprintBackend> = {}): {
  backend: FakeClosedSprintBackend
  calls: RecordedCall[]
} {
  const backend: FakeClosedSprintBackend = {
    teams: [
      { id: 1, name: 'Équipe Alpha', archived: false },
      { id: 2, name: 'Équipe Beta', archived: false },
    ],
    lists: {},
    sprints: {},
    meetingReports: {},
    activeSprintIds: [],
    listFailures: {},
    ...overrides,
  }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const list = /^\/api\/teams\/(\d+)\/closed-sprints$/.exec(path)
      const sprint = /^\/api\/sprints\/(\d+)$/.exec(path)
      const meeting = /^\/api\/sprints\/(\d+)\/meeting-report$/.exec(path)
      if (list === null && sprint === null && meeting === null) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })

      if (method !== 'GET') {
        return jsonResponse(405, { error: 'Method not allowed.' })
      }

      if (list !== null) {
        const teamId = Number(list[1])
        const team = backend.teams.find((candidate) => candidate.id === teamId)
        if (team === undefined) {
          return jsonResponse(404, { error: 'Team not found.' })
        }
        const failure = backend.listFailures[teamId]
        if (failure !== undefined) {
          return jsonResponse(failure.status, { error: failure.error })
        }
        return jsonResponse(200, { team, sprints: backend.lists[teamId] ?? [] })
      }

      if (meeting !== null) {
        const meetingSprintId = Number(meeting[1])
        if (backend.activeSprintIds.includes(meetingSprintId)) {
          return jsonResponse(409, { error: 'The sprint is still active.' })
        }
        const report = backend.meetingReports[meetingSprintId]
        if (report === undefined) {
          return jsonResponse(404, { error: 'Sprint not found.' })
        }
        const query = new URLSearchParams(url.split('?')[1] ?? '')
        const invalidId = ['project', 'type', 'assignee', 'team'].some((name) =>
          query.getAll(name).some((value) => !/^[1-9]\d*$/.test(value)),
        )
        const invalidStatus = query.getAll('status').some((value) => !['todo', 'in_progress', 'done'].includes(value))
        if (invalidId || invalidStatus) {
          return jsonResponse(422, { error: 'Invalid filter value.' })
        }
        return jsonResponse(200, report)
      }

      const sprintId = Number(sprint![1])
      if (backend.activeSprintIds.includes(sprintId)) {
        return jsonResponse(409, { error: 'The sprint is still active.' })
      }
      const detail = backend.sprints[sprintId]
      if (detail === undefined) {
        return jsonResponse(404, { error: 'Sprint not found.' })
      }
      return jsonResponse(200, detail)
    }),
  )

  return { backend, calls }
}
