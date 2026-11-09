import { afterEach, describe, expect, it, vi } from 'vitest'
import { approveTask, withdrawTaskApproval } from './tasks'
import { taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 095: the approval calls of the frontend (backend TASK 038, see
 * tests/Functional/ApprovalActions/ApprovalActionsApiTest.php).
 *
 * - approveTask(taskId) -> POST /api/tasks/{id}/approval (no body), resolves with the task JSON
 *   (200, `approvalCount` and `readyForWork` already updated);
 * - withdrawTaskApproval(taskId) -> DELETE /api/tasks/{id}/approval (no body), resolves with the
 *   task JSON;
 * - both send `Accept: application/json` and throw an Error carrying the API message ({"error"})
 *   on a refusal (409 creator / archived task, 404 unknown task, 403 deactivated actor), a generic
 *   message when the body is not JSON.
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

const calls = [
  ['approveTask', approveTask, 'POST'],
  ['withdrawTaskApproval', withdrawTaskApproval, 'DELETE'],
] as const

describe('approval API calls (TASK 095)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it.each(calls)('%s sends one request to /api/tasks/{id}/approval and resolves with the task JSON', async (_name, call, method) => {
    const task = taskDetail(7, { approvalCount: 1, readyForWork: true, requiredApprovals: 1 })
    const fetchMock = mockFetch(200, task)

    const result = await call(7)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit | undefined]
    expect(url).toBe('/api/tasks/7/approval')
    expect(init?.method).toBe(method)
    expect(new Headers(init?.headers).get('Accept')).toBe('application/json')
    expect(result).toEqual(task)
  })

  it.each(calls)('%s targets the given task', async (_name, call) => {
    const fetchMock = mockFetch(200, taskDetail(42))

    await call(42)

    expect((fetchMock.mock.calls[0] as [string])[0]).toBe('/api/tasks/42/approval')
  })

  it.each([
    [409, 'The creator of task #7 cannot approve it.'],
    [409, 'Task #7 is archived: its approvals cannot change.'],
    [404, 'Task not found.'],
    [403, 'This account has been deactivated.'],
  ])('approveTask throws the API message on a %i refusal', async (status, error) => {
    mockFetch(status, { error })

    await expect(approveTask(7)).rejects.toThrow(error)
  })

  it.each([
    [409, 'Task #7 is archived: its approvals cannot change.'],
    [404, 'Task not found.'],
  ])('withdrawTaskApproval throws the API message on a %i refusal', async (status, error) => {
    mockFetch(status, { error })

    await expect(withdrawTaskApproval(7)).rejects.toThrow(error)
  })

  it.each(calls)('%s throws a generic error when the refusal has no JSON body', async (_name, call) => {
    mockFetch(500, undefined)

    await expect(call(7)).rejects.toThrow(Error)
  })
})
