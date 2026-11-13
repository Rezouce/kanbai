import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { emptyHistory, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 107: the deletion and the archiving confirmed from the task detail (TASK 091, see
 * TaskDetailView.deletion.spec.ts) send the explicit confirmation flag the backend requires:
 * DELETE /api/tasks/{id} {"confirmed": true} (physical deletion) or
 * {"comment": <text>, "confirmed": true} (archiving). Cancelling sends nothing and keeps the task.
 * A refusal of the backend (UI bypassed) shows its explicit message.
 */

type Json = Record<string, unknown>

interface Call {
  method: string
  url: string
  body: unknown
}

const TASK_ID = 7
const TITLE = 'Fix the login page'

function closedSprintEntry(): Json {
  return {
    sprint: { id: 5, number: 1, name: 'Sprint 5', team: { id: 1, name: 'Équipe Alpha', archived: false }, startedAt: '2026-10-01T08:00:00.000+00:00', endedAt: '2026-10-14T08:00:00.000+00:00' },
    occurrence: {
      id: 50,
      addedAfterStart: false,
      addedAt: '2026-10-01T08:00:00.000+00:00',
      statusAtStart: 'todo',
      statusAtEnd: 'in_progress',
      plannedStoryPoints: 3,
      initialTotalStoryPoints: 3,
      expectedStatus: 'done',
      typeAtEntry: { id: 50, name: 'Feature' },
      doneStoryPoints: 0,
      revisedRemainingStoryPoints: 3,
      revisedTotalStoryPoints: 3,
    },
    closingComment: null,
    blockages: [],
  }
}

async function openTask(withSprint: boolean, deletionRefusals: Record<number, { status: number; error: string }> = {}) {
  installAccountBackend()
  const tasks = installTaskBackend({
    details: { [TASK_ID]: taskDetail(TASK_ID, { title: TITLE, actions: noActions({ delete: withSprint ? 'archive' : 'delete' }) }) },
    histories: withSprint ? { [TASK_ID]: { ...emptyHistory(TASK_ID), task: { id: TASK_ID, title: TITLE }, sprints: [closedSprintEntry()] } } : {},
    deletionRefusals,
  })
  const { wrapper } = await mountApp(`/tasks/${TASK_ID}`)
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return { wrapper, calls: tasks.calls as Call[], backend: tasks.backend }
}

function deletions(calls: Call[]): Call[] {
  return calls.filter((call) => call.method === 'DELETE' && call.url.split('?')[0] === `/api/tasks/${TASK_ID}`)
}

function body(call: Call): unknown {
  return typeof call.body === 'string' ? JSON.parse(call.body) : call.body
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

describe('task deletion confirmation flag (TASK 107)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('sends the flag with a confirmed physical deletion', async () => {
    const { wrapper, calls } = await openTask(false)
    await click(wrapper, 'action-delete')

    await click(wrapper, 'confirm-dialog-confirm')

    expect(deletions(calls).map(body)).toEqual([{ confirmed: true }])
  })

  it('sends the flag with a confirmed archiving and its comment', async () => {
    const { wrapper, calls } = await openTask(true)
    await click(wrapper, 'action-delete')
    await wrapper.get('[data-testid="task-deletion-comment"]').setValue('Abandoned')

    await click(wrapper, 'confirm-dialog-confirm')

    expect(deletions(calls).map(body)).toEqual([{ comment: 'Abandoned', confirmed: true }])
  })

  it.each([false, true])('changes no data when cancelled (took part in a sprint: %s)', async (withSprint) => {
    const { wrapper, calls, backend } = await openTask(withSprint)
    await click(wrapper, 'action-delete')

    await click(wrapper, 'confirm-dialog-cancel')

    expect(deletions(calls)).toEqual([])
    expect(backend.details[TASK_ID]).toBeDefined()
    expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  })

  it('shows the explicit message of a refused confirmation', async () => {
    const error = 'The deletion must be confirmed.'
    const { wrapper } = await openTask(false, { [TASK_ID]: { status: 422, error } })
    await click(wrapper, 'action-delete')

    await click(wrapper, 'confirm-dialog-confirm')

    expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toContain(error)
    expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  })
})
