import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchHealth } from './health'

function mockFetch(status: number, body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

describe('fetchHealth', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('calls GET /api/health and returns the parsed JSON', async () => {
    const fetchMock = mockFetch(200, { status: 'ok', database: 'ok' })

    const result = await fetchHealth()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock.mock.calls[0][0]).toBe('/api/health')
    expect(result).toEqual({ status: 'ok', database: 'ok' })
  })

  it('throws when the response is not successful', async () => {
    mockFetch(503, { status: 'error', database: 'error' })

    await expect(fetchHealth()).rejects.toThrow()
  })
})
