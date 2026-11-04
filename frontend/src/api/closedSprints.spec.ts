import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchClosedSprint, fetchClosedSprints } from './sprints'

/**
 * TASK 055: client side of the consultation of the closed sprints (frontend/src/api/sprints.ts).
 *
 * - fetchClosedSprints(teamId): GET /api/teams/{teamId}/closed-sprints with Accept:
 *   application/json, resolves with the parsed body {team, sprints} unchanged. On a non-2xx
 *   response, throws the API message ({"error"}) or "Closed sprints load failed with HTTP <status>".
 * - fetchClosedSprint(sprintId): GET /api/sprints/{sprintId} with Accept: application/json,
 *   resolves with the parsed body {id, number, name, team, startedAt, endedAt, items} unchanged.
 *   On a non-2xx response (404 unknown, 409 still active), throws the API message or
 *   "Closed sprint load failed with HTTP <status>".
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

describe('fetchClosedSprints', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the closed sprints of the team', async () => {
    const body = {
      team: { id: 3, name: 'Core', archived: false },
      sprints: [{ id: 9, number: 2, name: 'Sprint 2 - Core', startedAt: 'a', endedAt: 'b' }],
    }
    const fetchMock = mockFetch(200, body)

    await expect(fetchClosedSprints(3)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/3/closed-sprints')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message', async () => {
    mockFetch(404, { error: 'Team not found.' })

    await expect(fetchClosedSprints(3)).rejects.toThrow('Team not found.')
  })

  it('throws a generic message', async () => {
    mockFetch(500, {})

    await expect(fetchClosedSprints(3)).rejects.toThrow('Closed sprints load failed with HTTP 500')
  })
})

describe('fetchClosedSprint', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the closed sprint', async () => {
    const body = { id: 9, number: 2, name: 'Sprint 2 - Core', team: { id: 3 }, startedAt: 'a', endedAt: 'b', items: [] }
    const fetchMock = mockFetch(200, body)

    await expect(fetchClosedSprint(9)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/9')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message', async () => {
    mockFetch(409, { error: 'Sprint is still active.' })

    await expect(fetchClosedSprint(9)).rejects.toThrow('Sprint is still active.')
  })

  it('throws a generic message', async () => {
    mockFetch(401, {})

    await expect(fetchClosedSprint(9)).rejects.toThrow('Closed sprint load failed with HTTP 401')
  })
})
