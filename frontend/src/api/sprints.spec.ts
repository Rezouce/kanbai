import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchSprintTeamOptions } from './sprints'

/**
 * TASK 044 (client side of the sprint team choice, frontend/src/api/sprints.ts, to be created).
 *
 * fetchSprintTeamOptions(): GET /api/sprints/team-options with Accept: application/json.
 * Resolves with the parsed list of SprintTeamOption {id, name, member, hasActiveSprint}, unchanged
 * (server order: the developer's teams first). Throws on a non-2xx response with the API message
 * ({"error"}) when there is one, else "Sprint team options load failed with HTTP <status>".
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

const options = [
  { id: 4, name: 'Mine', member: true, hasActiveSprint: false },
  { id: 2, name: 'Other', member: false, hasActiveSprint: true },
]

describe('fetchSprintTeamOptions', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the team options and resolves with the list unchanged', async () => {
    const fetchMock = mockFetch(200, options)

    await expect(fetchSprintTeamOptions()).resolves.toEqual(options)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/team-options')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message on an error response', async () => {
    mockFetch(500, { error: 'Boom.' })

    await expect(fetchSprintTeamOptions()).rejects.toThrow('Boom.')
  })

  it('throws a generic message when the error response has no message', async () => {
    mockFetch(401, {})

    await expect(fetchSprintTeamOptions()).rejects.toThrow('Sprint team options load failed with HTTP 401')
  })
})
