import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchTaskDetail } from './tasks'

/**
 * TASK 070: client side of the detail of a task (frontend/src/api/tasks.ts).
 *
 * - fetchTaskDetail(taskId): GET /api/tasks/{taskId} with Accept: application/json, resolves with
 *   the parsed body unchanged (type TaskDetail: the task JSON plus approvals, comments, attachments,
 *   blockages and actions, see tests/Functional/TaskDetail/TaskDetailApiTest.php).
 * - On a non-2xx response, throws the API message ({"error"}) when there is one, otherwise
 *   "Task detail load failed with HTTP <status>".
 */

function mockFetch(status: number, body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

describe('fetchTaskDetail', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the detail of the task and resolves with the body unchanged', async () => {
    const body = {
      id: 7,
      title: 'Task',
      approvals: [],
      comments: [],
      attachments: [],
      blockages: [],
      actions: { edit: true, statusTargets: ['in_progress'], assign: true, approve: false, withdrawApproval: false, block: false, unblock: false, changeTeam: true, delete: 'delete', attachments: true },
    }
    const fetchMock = mockFetch(200, body)

    await expect(fetchTaskDetail(7)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/7')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message', async () => {
    mockFetch(404, { error: 'Task not found.' })

    await expect(fetchTaskDetail(7)).rejects.toThrow('Task not found.')
  })

  it('throws a generic message', async () => {
    mockFetch(500, {})

    await expect(fetchTaskDetail(7)).rejects.toThrow('Task detail load failed with HTTP 500')
  })
})
