import { afterEach, describe, expect, it, vi } from 'vitest'
import { deleteTask } from './tasks'
import { closeSprint } from './sprints'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 107: the definitive operations carry the explicit confirmation flag required by the backend
 * (see tests/Functional/Confirmations/ConfirmationFlagApiTest.php and docs/api.md). The clients
 * are only called once the user confirmed the ConfirmedAction prompt, so they always send
 * "confirmed": true.
 * - deleteTask(id, comment?): DELETE /api/tasks/{id} {"confirmed": true} plus "comment" when given;
 * - closeSprint(teamId, entries): POST /api/teams/{id}/active-sprint/closing
 *   {"tasks": entries, "confirmed": true}.
 * The 422 refusal of a missing confirmation is shown with the API message, like the other refusals.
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
  const [, init] = fetchMock.mock.calls[0]
  return JSON.parse(init?.body as string)
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('deleteTask sends the confirmation flag (TASK 107)', () => {
  it('confirms a physical deletion', async () => {
    const fetchMock = mockFetch(204, null)

    await deleteTask(7)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/tasks/7')
    expect(init?.method).toBe('DELETE')
    expect(sentBody(fetchMock)).toEqual({ confirmed: true })
  })

  it('confirms an archiving with its comment', async () => {
    const fetchMock = mockFetch(204, null)

    await deleteTask(7, 'Duplicate')

    expect(sentBody(fetchMock)).toEqual({ comment: 'Duplicate', confirmed: true })
  })

  it('throws the explicit API message of a refused confirmation', async () => {
    mockFetch(422, { error: 'The deletion must be confirmed.' })

    await expect(deleteTask(7)).rejects.toThrow('The deletion must be confirmed.')
  })
})

describe('closeSprint sends the confirmation flag (TASK 107)', () => {
  const entries = [{ taskId: 1, doneStoryPoints: 3, remainingStoryPoints: 0 }]

  it('confirms the definitive closing', async () => {
    const fetchMock = mockFetch(200, { id: 12, number: 3, name: 'Sprint 3', team: { id: 4, name: 'Core', archived: false }, startedAt: 'x', endedAt: 'y', taskIds: [1] })

    await closeSprint(4, entries)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/active-sprint/closing')
    expect(init?.method).toBe('POST')
    expect(sentBody(fetchMock)).toEqual({ tasks: entries, confirmed: true })
  })

  it('throws the explicit API message of a refused confirmation', async () => {
    mockFetch(422, { error: 'The sprint closing must be confirmed.' })

    await expect(closeSprint(4, entries)).rejects.toThrow('The sprint closing must be confirmed.')
  })
})

describe('close-sprint consequences (TASK 107)', () => {
  it('say the sprint cannot be reopened, on top of the counts', () => {
    const text = consequencesOf('close-sprint', { sprintName: 'Sprint 3', doneTaskCount: 4, remainingTaskCount: 1 }).join('\n')

    expect(text).toContain('Sprint 3')
    expect(text).toMatch(/clôtur/i)
    expect(text).toMatch(/rouvert/i)
  })
})
