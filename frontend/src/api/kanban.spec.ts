import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchKanban } from './kanban'

/**
 * TASK 039 (client side of the team Kanban, frontend/src/api/kanban.ts, to be created).
 *
 * fetchKanban(teamId, filters = {}): GET /api/teams/{teamId}/kanban. Filters map to repeated
 * query parameters, one per filter (values of one parameter are ORed, parameters are ANDed):
 *   projectIds -> project, typeIds -> type, assigneeIds -> assignee, teamIds -> team,
 *   statuses ('todo' | 'in_progress' | 'done') -> status.
 * An empty or absent filter adds no parameter; with no filter at all the URL has no query string.
 * Resolves with the parsed body, unchanged (shape: the server contract of TASK 039, typed by the
 * caller or by the module). Throws on a non-2xx response with the API message ({"error"}) when
 * there is one, else "Kanban load failed with HTTP <status>".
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

function parsedUrl(fetchMock: ReturnType<typeof vi.fn>): URL {
  const [url] = fetchMock.mock.calls[0]
  return new URL(url, 'http://localhost')
}

const board = {
  team: { id: 7, name: 'Team 7', archived: false },
  sprint: { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000Z' },
  columns: [
    { status: 'todo', title: 'To do', items: [{ id: 1, status: 'todo', backlogPosition: 0, blocked: false }] },
    { status: 'in_progress', title: 'In progress', items: [] },
    { status: 'done', title: 'Done', items: [] },
  ],
}

describe('fetchKanban', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('requests GET /api/teams/{teamId}/kanban without any query string when no filter is set', async () => {
    const fetchMock = mockFetch(200, board)

    await fetchKanban(7)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/7/kanban')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(new Headers(init?.headers).get('Accept')).toBe('application/json')
  })

  it('resolves with the parsed body, unchanged', async () => {
    mockFetch(200, board)

    const result = await fetchKanban(7)

    expect(result).toEqual(board)
  })

  it('resolves with a null sprint and the three empty columns when the team has no active sprint', async () => {
    const noSprint = {
      team: { id: 7, name: 'Team 7', archived: false },
      sprint: null,
      columns: [
        { status: 'todo', title: 'To do', items: [] },
        { status: 'in_progress', title: 'In progress', items: [] },
        { status: 'done', title: 'Done', items: [] },
      ],
    }
    mockFetch(200, noSprint)

    expect(await fetchKanban(7)).toEqual(noSprint)
  })

  it('sends each filter as repeated query parameters of its own name', async () => {
    const fetchMock = mockFetch(200, board)

    await fetchKanban(7, {
      projectIds: [1, 2],
      typeIds: [4],
      assigneeIds: [5, 6],
      teamIds: [7],
      statuses: ['todo', 'in_progress'],
    })

    const parsed = parsedUrl(fetchMock)
    expect(parsed.pathname).toBe('/api/teams/7/kanban')
    expect(parsed.searchParams.getAll('project')).toEqual(['1', '2'])
    expect(parsed.searchParams.getAll('type')).toEqual(['4'])
    expect(parsed.searchParams.getAll('assignee')).toEqual(['5', '6'])
    expect(parsed.searchParams.getAll('team')).toEqual(['7'])
    expect(parsed.searchParams.getAll('status')).toEqual(['todo', 'in_progress'])
  })

  it('adds no parameter for an empty filter array', async () => {
    const fetchMock = mockFetch(200, board)

    await fetchKanban(7, { projectIds: [], statuses: [] })

    const parsed = parsedUrl(fetchMock)
    expect(parsed.pathname).toBe('/api/teams/7/kanban')
    expect([...parsed.searchParams.keys()]).toEqual([])
  })

  it('sends only the filters that are set', async () => {
    const fetchMock = mockFetch(200, board)

    await fetchKanban(7, { statuses: ['done'] })

    const parsed = parsedUrl(fetchMock)
    expect([...parsed.searchParams.keys()]).toEqual(['status'])
    expect(parsed.searchParams.getAll('status')).toEqual(['done'])
  })

  it('throws the API error message on a 404 (unknown team)', async () => {
    mockFetch(404, { error: 'Team not found.' })

    await expect(fetchKanban(999)).rejects.toThrow('Team not found.')
  })

  it('throws the API error message on a 422 (invalid filter)', async () => {
    mockFetch(422, { error: 'The "status" filter must be todo, in_progress or done.' })

    await expect(fetchKanban(7, { statuses: ['done'] })).rejects.toThrow(
      'The "status" filter must be todo, in_progress or done.',
    )
  })

  it('throws on a 401 with the API error message', async () => {
    mockFetch(401, { error: 'Authentication required.' })

    await expect(fetchKanban(7)).rejects.toThrow('Authentication required.')
  })

  it('throws the generic message on a non-2xx response without a JSON body', async () => {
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

    await expect(fetchKanban(7)).rejects.toThrow('Kanban load failed with HTTP 500')
  })
})
