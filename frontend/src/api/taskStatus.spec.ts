import { afterEach, describe, expect, it, vi } from 'vitest'
import { updateTaskStatus } from './tasks'
import { kanbanItem } from '../testing/fakeKanbanBackend'

/**
 * TASK 097: updateTaskStatus(id, status) -> PUT /api/tasks/{id}/status with the JSON body
 * {"status"} (see docs/api.md and tests/Functional/StatusTransitions/StatusTransitionApiTest.php).
 * Resolves with the task JSON (200). Throws an Error carrying the API message ({"error"}) on a
 * refusal: 409 blocked task / transition not allowed / Done task outside an active sprint,
 * 403 inactive developer, 404 unknown task, 422 invalid status; a generic message when the body
 * is not JSON.
 */
function mockFetch(status: number, body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: status >= 200 && status < 300,
    status,
    json: async () => {
      if (body === undefined) {
        throw new SyntaxError('Unexpected end of JSON input')
      }
      return body
    },
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

describe('updateTaskStatus (TASK 097)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends PUT /api/tasks/{id}/status with {"status"} and resolves with the task JSON', async () => {
    const task = kanbanItem(7, { status: 'in_progress', assignees: [{ id: 1, name: 'Bob', avatar: null }] })
    const fetchMock = mockFetch(200, task)

    const result = await updateTaskStatus(7, 'in_progress')

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/tasks/7/status')
    expect(init.method).toBe('PUT')
    expect(JSON.parse(init.body as string)).toEqual({ status: 'in_progress' })
    const headers = new Headers(init.headers)
    expect(headers.get('Content-Type')).toBe('application/json')
    expect(headers.get('Accept')).toBe('application/json')
    expect(result).toEqual(task)
  })

  it.each(['todo', 'in_progress', 'done'] as const)('sends the target status %s as is', async (status) => {
    const fetchMock = mockFetch(200, kanbanItem(3, { status }))

    await updateTaskStatus(3, status)

    expect(JSON.parse((fetchMock.mock.calls[0] as [string, RequestInit])[1].body as string)).toEqual({ status })
  })

  it.each([
    [409, 'Task "Fix login" is blocked: its status cannot change until it is unblocked.'],
    [409, 'Task "Fix login" cannot move from todo to done.'],
    [409, 'Task "Fix login" is done and not in an active sprint: it cannot be reopened.'],
    [403, 'This account has been deactivated.'],
    [404, 'Task not found.'],
    [422, '"status" must be "todo", "in_progress" or "done".'],
  ])('throws the API message on a %i refusal', async (status, error) => {
    mockFetch(status, { error })

    await expect(updateTaskStatus(7, 'done')).rejects.toThrow(error)
  })

  it('throws a generic error when the refusal has no JSON body', async () => {
    mockFetch(500, undefined)

    await expect(updateTaskStatus(7, 'done')).rejects.toThrow(Error)
  })
})
