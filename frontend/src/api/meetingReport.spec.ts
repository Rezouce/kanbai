import { afterEach, describe, expect, it, vi } from 'vitest'
import { emptyTaskFilters } from './taskFilters'
import { fetchMeetingReport } from './sprints'

/**
 * TASK 058: client side of the meeting view (frontend/src/api/sprints.ts).
 *
 * - fetchMeetingReport(sprintId, filters?): GET /api/sprints/{sprintId}/meeting-report with the
 *   filters as repeated query parameters (project, type, assignee, team, status; empty lists add
 *   nothing, no query string when there is no filter), Accept: application/json. Resolves with the
 *   parsed body {sprint, rows} unchanged. On a non-2xx response, throws the API message or
 *   "Meeting report load failed with HTTP <status>".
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

describe('fetchMeetingReport', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the report without query string when there is no filter', async () => {
    const body = { sprint: { id: 9 }, rows: [] }
    const fetchMock = mockFetch(200, body)

    await expect(fetchMeetingReport(9)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/9/meeting-report')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('sends the active filters as repeated query parameters', async () => {
    const fetchMock = mockFetch(200, { sprint: { id: 9 }, rows: [] })

    await fetchMeetingReport(9, {
      ...emptyTaskFilters(),
      projectIds: [1, 2],
      statuses: ['done'],
    })

    const [url] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/9/meeting-report?project=1&project=2&status=done')
  })

  it('throws the API message', async () => {
    mockFetch(409, { error: 'Sprint still active.' })

    await expect(fetchMeetingReport(9)).rejects.toThrow('Sprint still active.')
  })

  it('throws a generic message', async () => {
    mockFetch(500, {})

    await expect(fetchMeetingReport(9)).rejects.toThrow('Meeting report load failed with HTTP 500')
  })
})
