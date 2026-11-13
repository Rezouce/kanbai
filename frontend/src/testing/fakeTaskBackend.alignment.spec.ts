import { afterEach, describe, expect, it, vi } from 'vitest'
import { installTaskBackend, noActions, statusRefusalMessages, statusTargetsOf, taskDetail } from './fakeTaskBackend'

/**
 * TASK 175: the fake task backend is aligned on App\Service\Task\TaskActions and
 * TaskStatusTransition (TASK 119): outside an active sprint no status target is offered, whatever
 * the status, and PUT /api/tasks/{id}/status is refused with 409 (the message of
 * StatusTransitionOutsideActiveSprintException); a Done task keeps its own refusal
 * (ReopeningOutsideActiveSprintException).
 */

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('statusTargetsOf (TaskActions)', () => {
  it.each(['todo', 'in_progress', 'done'])('offers no target to a %s task outside an active sprint', (status) => {
    expect(statusTargetsOf(status, false, false)).toEqual([])
  })

  it('offers the allowed transitions in an active sprint', () => {
    expect(statusTargetsOf('todo', false, true)).toEqual(['in_progress'])
    expect(statusTargetsOf('in_progress', false, true)).toEqual(['todo', 'done'])
    expect(statusTargetsOf('done', false, true)).toEqual(['in_progress', 'todo'])
  })

  it('offers no target to a blocked task', () => {
    expect(statusTargetsOf('in_progress', true, true)).toEqual([])
  })
})

describe('PUT /api/tasks/{id}/status outside an active sprint', () => {
  async function put(status: string, target: string): Promise<{ status: number; body: unknown }> {
    installTaskBackend({ details: { 7: taskDetail(7, { title: 'Backlog task', status, actions: noActions() }) } })
    const response = await fetch('/api/tasks/7/status', { method: 'PUT', body: JSON.stringify({ status: target }) })
    return { status: response.status, body: await response.json() }
  }

  it('refuses to start a task of the backlog', async () => {
    expect(await put('todo', 'in_progress')).toEqual({
      status: 409,
      body: { error: statusRefusalMessages.outsideActiveSprint('Backlog task') },
    })
  })

  it('refuses to move an in-progress task of the backlog', async () => {
    expect((await put('in_progress', 'done')).status).toBe(409)
  })

  it('keeps the reopening refusal for a Done task', async () => {
    expect(await put('done', 'todo')).toEqual({ status: 409, body: { error: statusRefusalMessages.reopening('Backlog task') } })
  })
})
