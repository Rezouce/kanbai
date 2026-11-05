import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchBacklog } from './backlog'
import { emptyTaskFilters } from './taskFilters'
import { fetchClosedSprint } from './sprints'

/**
 * TASK 057: the filters reach the API as repeated query parameters (project, type, assignee, team,
 * status), on the backlog (GET /api/teams/{id}/backlog) and on a closed sprint
 * (GET /api/sprints/{id}). With no filter, the URLs are the ones without any filter parameter.
 */

function mockFetch(body: unknown = {}) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: true,
    status: 200,
    json: async () => body,
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function requestedUrl(fetchMock: ReturnType<typeof mockFetch>): URL {
  const [url] = fetchMock.mock.calls[0]
  return new URL(String(url), 'http://localhost')
}

describe('fetchBacklog with filters', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends the filters as repeated parameters next to the flags', async () => {
    const fetchMock = mockFetch({ team: {}, items: [] })

    await fetchBacklog(3, {
      ...emptyTaskFilters(),
      projectIds: [1],
      typeIds: [2, 4],
      assigneeIds: [5],
      teamIds: [3],
      statuses: ['todo', 'done'],
      includeDone: true,
    })

    const url = requestedUrl(fetchMock)
    expect(url.pathname).toBe('/api/teams/3/backlog')
    expect(url.searchParams.getAll('project')).toEqual(['1'])
    expect(url.searchParams.getAll('type')).toEqual(['2', '4'])
    expect(url.searchParams.getAll('assignee')).toEqual(['5'])
    expect(url.searchParams.getAll('team')).toEqual(['3'])
    expect(url.searchParams.getAll('status')).toEqual(['todo', 'done'])
    expect(url.searchParams.get('includeDone')).toBe('true')
    expect(url.searchParams.get('includeInActiveSprint')).toBe('false')
  })

  it('sends no filter parameter when no filter is set', async () => {
    const fetchMock = mockFetch({ team: {}, items: [] })

    await fetchBacklog(3)

    const url = requestedUrl(fetchMock)
    for (const name of ['project', 'type', 'assignee', 'team', 'status']) {
      expect(url.searchParams.has(name)).toBe(false)
    }
  })
})

describe('fetchClosedSprint with filters', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the sprint without query string when no filter is set', async () => {
    const fetchMock = mockFetch({ id: 9, items: [] })

    await fetchClosedSprint(9)

    const [url] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/9')
  })

  it('sends the filters as repeated parameters', async () => {
    const fetchMock = mockFetch({ id: 9, items: [] })

    await fetchClosedSprint(9, { ...emptyTaskFilters(), projectIds: [6], statuses: ['done'], assigneeIds: [2, 3] })

    const url = requestedUrl(fetchMock)
    expect(url.pathname).toBe('/api/sprints/9')
    expect(url.searchParams.getAll('project')).toEqual(['6'])
    expect(url.searchParams.getAll('status')).toEqual(['done'])
    expect(url.searchParams.getAll('assignee')).toEqual(['2', '3'])
  })

  it('throws the API message on a 422 invalid filter', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 422,
      json: async () => ({ error: 'The "status" filter must be todo, in_progress or done.' }),
    }))

    await expect(fetchClosedSprint(9, { ...emptyTaskFilters(), statuses: ['todo'] })).rejects.toThrow(
      'The "status" filter must be todo, in_progress or done.',
    )
  })
})
