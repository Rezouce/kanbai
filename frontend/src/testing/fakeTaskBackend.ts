import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake task detail API (TASK 070 / 056 contract, see tests/Functional/TaskDetail/TaskDetailApiTest.php
 * and TaskHistoryApiTest.php), installed on top of the current global fetch (install the account
 * backend first when the whole app is mounted): requests under /api/tasks are answered here, any
 * other request is passed to the previous fetch.
 *
 * - GET /api/tasks/{id}         -> 200 the detail JSON | 404 {"error": "Task not found."};
 * - GET /api/tasks/{id}/history -> 200 the history JSON | 404 {"error": "Task not found."};
 * - POST /api/tasks/{id}/assignees/me (TASK 033) -> 200 the task JSON (the detail without its
 *   detail-only keys: approvals, comments, attachments, blockages, actions) with the current
 *   developer (`me`, Bob id 1 like GET /api/me of fakeAccountBackend) appended to the assignees,
 *   idempotent | 404 unknown task | the refusal of `assignmentRefusals[id]`, nothing changed;
 * - DELETE /api/tasks/{id}/assignees/{developerId} -> 200 the task JSON without that assignee
 *   (no-op when not assigned) | 404 unknown task | the refusal of `assignmentRefusals[id]`;
 * - DELETE /api/tasks/{id} (TASK 034, optional body {"comment"}) -> 404 unknown task | the refusal
 *   of `deletionRefusals[id]` (e.g. 409 Done task or task in an active sprint), nothing changed |
 *   when the history of the task has sprints: ARCHIVING, the comment is mandatory (missing or
 *   blank -> 422 {"error"}), then 204 and the history gets `archive` {archivedAt, archivedBy: me,
 *   comment} and the detail `actions.delete` false | otherwise PHYSICAL deletion: 204, the detail
 *   and the history are removed (GET -> 404);
 * - anything else under /api/tasks -> 404 {"error": "Not found."}.
 */

type Json = Record<string, unknown>

export interface FakeTaskBackend {
  /** Detail JSON (GET /api/tasks/{id}) by task id. */
  details: Record<number, Json>
  /** History JSON (GET /api/tasks/{id}/history) by task id; a default empty history otherwise. */
  histories: Record<number, Json>
  /** The logged-in developer, assigned by POST .../assignees/me. */
  me: Json
  /** Business refusal of the assignee changes of a task (e.g. 409 blocked task, 403 deactivated actor). */
  assignmentRefusals: Record<number, { status: number; error: string }>
  /** Business refusal of DELETE /api/tasks/{id} (e.g. 409 Done task, 409 task in an active sprint). */
  deletionRefusals: Record<number, { status: number; error: string }>
}

/** Date of the archiving done by the fake DELETE /api/tasks/{id}. */
export const ARCHIVED_AT = '2026-10-09T08:00:00.000+00:00'

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

const doc = (text: string): Json => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

export const ALICE = { id: 1, name: 'Alice', avatar: null }
export const CAROL = { id: 3, name: 'Carol', avatar: null }
/** The developer logged in by fakeAccountBackend (GET /api/me: id 1, "Bob"). */
export const ME = { id: 1, name: 'Bob', avatar: null }

const DETAIL_ONLY_KEYS = ['approvals', 'comments', 'attachments', 'blockages', 'actions']

/** The task JSON (TaskView) of a detail JSON, as returned by the assignment routes. */
function taskView(detail: Json): Json {
  return Object.fromEntries(Object.entries(detail).filter(([key]) => !DETAIL_ONLY_KEYS.includes(key)))
}

/** Actions of GET /api/tasks/{id} with every action unavailable, then the overrides. */
export function noActions(overrides: Json = {}): Json {
  return {
    edit: false,
    statusTargets: [],
    assign: false,
    approve: false,
    withdrawApproval: false,
    block: false,
    unblock: false,
    changeTeam: false,
    delete: false,
    ...overrides,
  }
}

/** A complete detail JSON (GET /api/tasks/{id}) for task `id`, then the overrides. */
export function taskDetail(id: number, overrides: Json = {}): Json {
  return {
    id,
    title: `Task ${id}`,
    description: doc(`Description of task ${id}`),
    dod: doc(`DoD of task ${id}`),
    project: { id: 30, name: 'Kanbai project' },
    team: { id: 1, name: 'Équipe Alpha' },
    type: { id: 50, name: 'Feature' },
    storyPoints: 3,
    status: 'todo',
    backlogPosition: 0,
    blocked: false,
    readyForWork: false,
    approvalCount: 0,
    requiredApprovals: 2,
    creator: ALICE,
    assignees: [],
    createdAt: '2026-10-01T08:00:00.000+00:00',
    updatedAt: '2026-10-02T08:00:00.000+00:00',
    approvals: [],
    comments: [],
    attachments: [],
    blockages: [],
    actions: noActions(),
    ...overrides,
  }
}

/** An empty history JSON (GET /api/tasks/{id}/history) for task `id`. */
export function emptyHistory(id: number): Json {
  return { task: { id, title: `Task ${id}` }, archive: null, sprints: [], blockages: [] }
}

/**
 * Installs the fake task API on top of the current global fetch. Returns the backend state and the
 * task calls only.
 */
export function installTaskBackend(overrides: Partial<FakeTaskBackend> = {}): {
  backend: FakeTaskBackend
  calls: RecordedCall[]
} {
  const backend: FakeTaskBackend = { details: {}, histories: {}, me: ME, assignmentRefusals: {}, deletionRefusals: {}, ...overrides }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      if (path !== '/api/tasks' && !path.startsWith('/api/tasks/')) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })

      const assignment = /^\/api\/tasks\/(\d+)\/assignees\/(me|\d+)$/.exec(path)
      if (assignment !== null && ((method === 'POST' && assignment[2] === 'me') || (method === 'DELETE' && assignment[2] !== 'me'))) {
        const id = Number(assignment[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const refusal = backend.assignmentRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error })
        }
        const assignees = detail.assignees as Array<{ id: number }>
        if (method === 'POST') {
          if (!assignees.some((assignee) => assignee.id === backend.me.id)) {
            detail.assignees = [...assignees, { ...backend.me }]
          }
        } else {
          detail.assignees = assignees.filter((assignee) => assignee.id !== Number(assignment[2]))
        }
        detail.updatedAt = '2026-10-09T08:00:00.000+00:00'
        return jsonResponse(200, taskView(detail))
      }

      const deletion = /^\/api\/tasks\/(\d+)$/.exec(path)
      if (deletion !== null && method === 'DELETE') {
        const id = Number(deletion[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const refusal = backend.deletionRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error })
        }
        const history = backend.histories[id] ?? emptyHistory(id)
        if ((history.sprints as unknown[]).length > 0) {
          const comment = (body as { comment?: unknown } | undefined)?.comment
          if (typeof comment !== 'string' || comment.trim() === '') {
            return jsonResponse(422, { error: 'A comment is required to archive a task that took part in a sprint.' })
          }
          backend.histories[id] = { ...history, archive: { archivedAt: ARCHIVED_AT, archivedBy: { ...backend.me }, comment } }
          detail.actions = { ...(detail.actions as Json), delete: false, edit: false, changeTeam: false }
          return jsonResponse(204)
        }
        delete backend.details[id]
        delete backend.histories[id]
        return jsonResponse(204)
      }

      const match = /^\/api\/tasks\/(\d+)(\/history)?$/.exec(path)
      if (method !== 'GET' || match === null) {
        return jsonResponse(404, { error: 'Not found.' })
      }
      const id = Number(match[1])
      const detail = backend.details[id]
      if (detail === undefined) {
        return jsonResponse(404, { error: 'Task not found.' })
      }

      return jsonResponse(200, match[2] ? (backend.histories[id] ?? emptyHistory(id)) : detail)
    }),
  )

  return { backend, calls }
}
