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
 * - anything else under /api/tasks -> 404 {"error": "Not found."}.
 */

type Json = Record<string, unknown>

export interface FakeTaskBackend {
  /** Detail JSON (GET /api/tasks/{id}) by task id. */
  details: Record<number, Json>
  /** History JSON (GET /api/tasks/{id}/history) by task id; a default empty history otherwise. */
  histories: Record<number, Json>
}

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
  const backend: FakeTaskBackend = { details: {}, histories: {}, ...overrides }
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
