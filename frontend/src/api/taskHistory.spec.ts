import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchTaskHistory } from './tasks'

/**
 * TASK 056: client side of the history of a task (frontend/src/api/tasks.ts).
 *
 * - fetchTaskHistory(taskId): GET /api/tasks/{taskId}/history with Accept: application/json,
 *   resolves with the parsed body {task, archive, sprints, blockages} unchanged (type TaskHistory).
 *   On a non-2xx response, throws the API message ({"error"}) or
 *   "Task history load failed with HTTP <status>".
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

describe('fetchTaskHistory', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the history of the task', async () => {
    const body = { task: { id: 7, title: 'Task' }, archive: null, sprints: [], blockages: [] }
    const fetchMock = mockFetch(200, body)

    await expect(fetchTaskHistory(7)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/7/history')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message', async () => {
    mockFetch(404, { error: 'Task not found.' })

    await expect(fetchTaskHistory(7)).rejects.toThrow('Task not found.')
  })

  it('throws a generic message', async () => {
    mockFetch(500, {})

    await expect(fetchTaskHistory(7)).rejects.toThrow('Task history load failed with HTTP 500')
  })
})
