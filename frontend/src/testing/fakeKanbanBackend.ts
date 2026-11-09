import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'
import { taskDetail } from './fakeTaskBackend'

/**
 * Fake Kanban API (TASK 039 contract, see tests/Functional/Kanban/TeamKanbanApiTest.php), installed
 * on top of the current global fetch (install installAccountBackend first when the whole app is
 * mounted): GET /api/teams/{id}/kanban is answered here, any other request is passed to the
 * previous fetch.
 *
 * - GET /api/teams/{id}/kanban[?project=&type=&assignee=&team=&status=] ->
 *   200 {team: {id, name, archived}, sprint: {id, number, name, startedAt} | null, columns: [
 *   {status: 'todo', title: 'To do', items}, {status: 'in_progress', title: 'In progress', items},
 *   {status: 'done', title: 'Done', items}]}: always the three columns, in this order, even when
 *   empty or filtered. Items = the task JSON of the tasks of the active sprint (Done included),
 *   each in the column of its status, ordered by backlogPosition ASC. No active sprint -> sprint
 *   null and the three columns empty. Filters: values of one parameter ORed, parameters ANDed
 *   (project = project.id, type = type.id, assignee = any assignee id, team = team.id, status);
 *   they only restrict the items, never the order;
 * - 422 {"error"} for an invalid filter value (not a positive integer, unknown status);
 * - 404 {"error": "Team not found."} for an unknown team;
 * - `refusal`, when set, is returned instead of the board.
 */

type Json = Record<string, unknown>

export interface FakeKanbanTeam {
  id: number
  name: string
  archived: boolean
}

export interface FakeKanbanSprint {
  id: number
  number: number
  name: string
  startedAt: string
}

export interface FakeKanbanBoard {
  team: FakeKanbanTeam
  /** The active sprint of the team, null when it has none (the items are then ignored). */
  sprint: FakeKanbanSprint | null
  /** Task JSON of the tasks of the active sprint, any order (served sorted by backlogPosition). */
  items: Json[]
}

export interface FakeKanbanBackend {
  /** Board by team id; an absent team answers 404. */
  boards: Record<number, FakeKanbanBoard>
  /** Returned instead of the board when set (e.g. 500). */
  refusal: { status: number; error: string } | null
}

const DETAIL_ONLY_KEYS = ['approvals', 'comments', 'attachments', 'blockages', 'actions']

const COLUMNS = [
  { status: 'todo', title: 'To do' },
  { status: 'in_progress', title: 'In progress' },
  { status: 'done', title: 'Done' },
] as const

/** A Kanban item: the task JSON of the API (TaskView, no detail-only key) for task `id`, then the overrides. */
export function kanbanItem(id: number, overrides: Json = {}): Json {
  const detail = taskDetail(id, overrides)
  return Object.fromEntries(Object.entries(detail).filter(([key]) => !DETAIL_ONLY_KEYS.includes(key)))
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function idsOf(params: URLSearchParams, name: string): number[] | null {
  const values = params.getAll(name)
  if (!values.every((value) => /^[1-9]\d*$/.test(value))) {
    return null
  }
  return values.map(Number)
}

function matches(item: Json, filters: Record<string, number[] | string[]>): boolean {
  const project = (item.project as { id: number }).id
  const type = (item.type as { id: number }).id
  const team = (item.team as { id: number }).id
  const assignees = (item.assignees as Array<{ id: number }>).map((assignee) => assignee.id)
  const { project: projects, type: types, team: teams, assignee: wanted, status: statuses } = filters as {
    project: number[]
    type: number[]
    team: number[]
    assignee: number[]
    status: string[]
  }
  return (
    (projects.length === 0 || projects.includes(project)) &&
    (types.length === 0 || types.includes(type)) &&
    (teams.length === 0 || teams.includes(team)) &&
    (wanted.length === 0 || wanted.some((id) => assignees.includes(id))) &&
    (statuses.length === 0 || statuses.includes(item.status as string))
  )
}

/**
 * Installs the fake Kanban API on top of the current global fetch. Returns the backend state and
 * the Kanban calls only (url with its query string).
 */
export function installKanbanBackend(overrides: Partial<FakeKanbanBackend> = {}): {
  backend: FakeKanbanBackend
  calls: RecordedCall[]
} {
  const backend: FakeKanbanBackend = { boards: {}, refusal: null, ...overrides }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const [path, query = ''] = url.split('?')
      const match = /^\/api\/teams\/(\d+)\/kanban$/.exec(path)
      if (match === null) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const method = (init?.method ?? 'GET').toUpperCase()
      calls.push({ method, url, body: init?.body })
      if (method !== 'GET') {
        return jsonResponse(405, { error: 'Method not allowed.' })
      }
      if (backend.refusal !== null) {
        return jsonResponse(backend.refusal.status, { error: backend.refusal.error })
      }

      const board = backend.boards[Number(match[1])]
      if (board === undefined) {
        return jsonResponse(404, { error: 'Team not found.' })
      }

      const params = new URLSearchParams(query)
      const filters = {
        project: idsOf(params, 'project'),
        type: idsOf(params, 'type'),
        assignee: idsOf(params, 'assignee'),
        team: idsOf(params, 'team'),
        status: params.getAll('status'),
      }
      if (
        Object.values(filters).some((values) => values === null) ||
        !filters.status.every((status) => ['todo', 'in_progress', 'done'].includes(status))
      ) {
        return jsonResponse(422, { error: 'Invalid filter value.' })
      }

      const items =
        board.sprint === null
          ? []
          : [...board.items]
              .filter((item) => matches(item, filters as Record<string, number[] | string[]>))
              .sort((a, b) => (a.backlogPosition as number) - (b.backlogPosition as number))

      return jsonResponse(200, {
        team: board.team,
        sprint: board.sprint,
        columns: COLUMNS.map((column) => ({
          ...column,
          items: items.filter((item) => item.status === column.status),
        })),
      })
    }),
  )

  return { backend, calls }
}
