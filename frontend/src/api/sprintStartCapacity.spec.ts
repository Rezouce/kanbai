import { afterEach, describe, expect, it, vi } from 'vitest'
import { startSprint } from './sprints'

/**
 * TASK 100: startSprint(teamId, planned, confirmMissingStoryPoints = false,
 * confirmCapacityWarning = false) also sends "confirmCapacityWarning": true when the user
 * confirmed the capacity warning (read by src/Controller/Api/SprintStartController.php, required
 * by src/Service/Sprint/SprintStart.php). Like confirmMissingStoryPoints, the key is left out
 * when false. Both confirmations are independent.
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

function sentBody(fetchMock: ReturnType<typeof mockFetch>): unknown {
  return JSON.parse(fetchMock.mock.calls[0][1]?.body as string)
}

describe('startSprint: capacity warning confirmation (TASK 100)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends confirmCapacityWarning alone', async () => {
    const fetchMock = mockFetch(201, {})

    await startSprint(4, { 1: 2 }, false, true)

    expect(fetchMock.mock.calls[0][0]).toBe('/api/teams/4/sprints')
    expect(sentBody(fetchMock)).toEqual({
      tasks: [{ taskId: 1, storyPoints: 2 }],
      confirmCapacityWarning: true,
    })
  })

  it('sends both confirmations', async () => {
    const fetchMock = mockFetch(201, {})

    await startSprint(4, { 2: null, 1: 2 }, true, true)

    expect(sentBody(fetchMock)).toEqual({
      tasks: [
        { taskId: 1, storyPoints: 2 },
        { taskId: 2, storyPoints: null },
      ],
      confirmMissingStoryPoints: true,
      confirmCapacityWarning: true,
    })
  })

  it('sends no capacity confirmation by default', async () => {
    const fetchMock = mockFetch(201, {})

    await startSprint(4, { 1: 2 }, true)

    expect(sentBody(fetchMock)).toEqual({
      tasks: [{ taskId: 1, storyPoints: 2 }],
      confirmMissingStoryPoints: true,
    })
  })

  it('throws the API message when the server still refuses the start', async () => {
    mockFetch(422, { error: 'The capacity warning must be confirmed.' })

    await expect(startSprint(4, { 1: 2 }, false, false)).rejects.toThrow('The capacity warning must be confirmed.')
  })
})
