import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchBacklog, moveBacklogTask } from './backlog'

/**
 * TASK 036 (client side of the backlog reordering, frontend/src/api/backlog.ts).
 *
 * - moveBacklogTask(taskId, target) with target = exactly one of {position: 'top' | 'bottom'},
 *   {beforeTaskId: number}, {afterTaskId: number}: PUT /api/tasks/{taskId}/backlog-position with
 *   a JSON body holding only that target. Resolves with the parsed body ({items: [{id,
 *   backlogPosition}]}, the team backlog after the move, ordered ASC). Throws on a non-2xx
 *   response, with the API message ({"error"}) when there is one.
 * - fetchBacklog(teamId, { includeDone, includeInActiveSprint }): GET /api/teams/{teamId}/backlog
 *   with the two flags as query parameters; both hidden by default (TASK 035). Resolves with the
 *   parsed body, unchanged. Assumption: the GET route and its response shape are those of TASK 035,
 *   not specified by TASK 036; only the URL path and the flags are asserted here.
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

const reordered = {
  items: [
    { id: 3, backlogPosition: -1 },
    { id: 1, backlogPosition: 0 },
    { id: 2, backlogPosition: 10 },
  ],
}

describe('moveBacklogTask', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends PUT /api/tasks/{id}/backlog-position with a JSON body and resolves with the backlog positions', async () => {
    const fetchMock = mockFetch(200, reordered)

    const result = await moveBacklogTask(3, { position: 'top' })

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/3/backlog-position')
    expect(init.method).toBe('PUT')
    expect(new Headers(init.headers).get('Content-Type')).toBe('application/json')
    expect(JSON.parse(init.body)).toEqual({ position: 'top' })
    expect(result).toEqual(reordered)
  })

  it('sends only the position "bottom" target when asked for the bottom', async () => {
    const fetchMock = mockFetch(200, reordered)

    await moveBacklogTask(3, { position: 'bottom' })

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/3/backlog-position')
    expect(JSON.parse(init.body)).toEqual({ position: 'bottom' })
  })

  it('sends beforeTaskId alone for a move before a task', async () => {
    const fetchMock = mockFetch(200, reordered)

    await moveBacklogTask(3, { beforeTaskId: 1 })

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/3/backlog-position')
    expect(init.method).toBe('PUT')
    const body = JSON.parse(init.body)
    expect(body).toEqual({ beforeTaskId: 1 })
    expect(Object.keys(body)).toEqual(['beforeTaskId'])
  })

  it('sends afterTaskId alone for a move after a task', async () => {
    const fetchMock = mockFetch(200, reordered)

    await moveBacklogTask(3, { afterTaskId: 2 })

    const [, init] = fetchMock.mock.calls[0]
    const body = JSON.parse(init.body)
    expect(body).toEqual({ afterTaskId: 2 })
    expect(Object.keys(body)).toEqual(['afterTaskId'])
  })

  it('throws the API error message on a 409 (task in an active sprint)', async () => {
    mockFetch(409, { error: 'Task "Login" is in an active sprint: it is locked until the sprint is closed.' })

    await expect(moveBacklogTask(3, { position: 'top' })).rejects.toThrow(
      'Task "Login" is in an active sprint: it is locked until the sprint is closed.',
    )
  })

  it('throws on a 422 (invalid reference), with the API error message when there is one', async () => {
    mockFetch(422, { error: 'The reference task belongs to another team.' })

    await expect(moveBacklogTask(3, { beforeTaskId: 99 })).rejects.toThrow('The reference task belongs to another team.')
  })

  it('throws on a non-2xx response without a JSON body', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: false,
        status: 500,
        json: async () => {
          throw new SyntaxError('Unexpected token < in JSON')
        },
      }),
    )

    await expect(moveBacklogTask(3, { position: 'bottom' })).rejects.toThrow()
  })
})

describe('fetchBacklog', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('requests the team backlog with the done and active-sprint tasks hidden by default', async () => {
    const fetchMock = mockFetch(200, reordered)

    const result = await fetchBacklog(7, { includeDone: false, includeInActiveSprint: false })

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url] = fetchMock.mock.calls[0]
    const parsed = new URL(url, 'http://localhost')
    expect(parsed.pathname).toBe('/api/teams/7/backlog')
    expect(parsed.searchParams.get('includeDone') ?? 'false').toBe('false')
    expect(parsed.searchParams.get('includeInActiveSprint') ?? 'false').toBe('false')
    expect(result).toEqual(reordered)
  })

  it('asks for the done and active-sprint tasks when the flags are set', async () => {
    const fetchMock = mockFetch(200, reordered)

    await fetchBacklog(7, { includeDone: true, includeInActiveSprint: true })

    const [url] = fetchMock.mock.calls[0]
    const parsed = new URL(url, 'http://localhost')
    expect(parsed.pathname).toBe('/api/teams/7/backlog')
    expect(parsed.searchParams.get('includeDone')).toBe('true')
    expect(parsed.searchParams.get('includeInActiveSprint')).toBe('true')
  })

  it('asks for only the flags that are set', async () => {
    const fetchMock = mockFetch(200, reordered)

    await fetchBacklog(7, { includeDone: true })

    const [url] = fetchMock.mock.calls[0]
    const parsed = new URL(url, 'http://localhost')
    expect(parsed.searchParams.get('includeDone')).toBe('true')
    expect(parsed.searchParams.get('includeInActiveSprint') ?? 'false').toBe('false')
  })
})
