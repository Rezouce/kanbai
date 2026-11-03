import { afterEach, describe, expect, it, vi } from 'vitest'
import { updateTask } from './tasks'

/**
 * TASK 027: updateTask(id, patch) -> PATCH /api/tasks/{id} with a JSON body containing only the
 * given keys (null clears description / dod), resolves with the task detail JSON, throws on a
 * non-2xx response.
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

const description = {
  type: 'doc',
  content: [
    { type: 'paragraph', content: [{ type: 'text', text: 'Users cannot log in.', marks: [{ type: 'bold' }] }] },
    { type: 'image', attrs: { attachmentId: 12 } },
  ],
}

const task = {
  id: 7,
  title: 'Fix login',
  description,
  dod: null,
  project: { id: 1, name: 'Website' },
  team: { id: 2, name: 'Core' },
  type: { id: 3, name: 'Feature' },
  storyPoints: null,
  status: 'todo',
  backlogPosition: 0,
  blocked: false,
  readyForWork: false,
  approvalCount: 0,
  requiredApprovals: 2,
  creator: { id: 4, name: 'Alice', avatar: null },
  assignees: [],
  createdAt: '2026-11-03T08:00:00+00:00',
  updatedAt: '2026-11-03T08:00:00+00:00',
}

describe('updateTask', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends PATCH /api/tasks/{id} with a JSON body and returns the task', async () => {
    const fetchMock = mockFetch(200, task)

    const result = await updateTask(7, { title: 'Fix login', description })

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/7')
    expect(init.method).toBe('PATCH')
    expect(new Headers(init.headers).get('Content-Type')).toBe('application/json')
    expect(JSON.parse(init.body)).toEqual({ title: 'Fix login', description })
    expect(result).toEqual(task)
  })

  it('only sends the given keys and keeps null to clear a field', async () => {
    const fetchMock = mockFetch(200, { ...task, dod: null })

    await updateTask(7, { dod: null })

    const body = JSON.parse(fetchMock.mock.calls[0][1].body)
    expect(body).toEqual({ dod: null })
    expect(Object.keys(body)).toEqual(['dod'])
  })

  it('throws when the response is not successful', async () => {
    mockFetch(422, { error: 'Invalid rich text.' })

    await expect(updateTask(7, { description: { type: 'doc', content: [{ type: 'iframe' }] } })).rejects.toThrow()
  })

  it('throws when the task does not exist', async () => {
    mockFetch(404, { error: 'Task not found.' })

    await expect(updateTask(999, { title: 'Anything' })).rejects.toThrow()
  })
})
