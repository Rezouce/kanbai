import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { ARCHIVED_AT, ME, emptyHistory, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'
import TaskHistory from '../components/task/TaskHistory.vue'

/**
 * TASK 091: deletion and archiving of a task from its detail page (/tasks/:id), and the archiving
 * comment in the task history.
 *
 * Contract used by these tests (API of TASK 034, see tests/Functional/TaskDeletion/TaskDeletionApiTest.php):
 * - DELETE /api/tasks/{id}, body {"comment"}: 204; 409 {"error"} Done task / task in an active
 *   sprint / archived task; 422 {"error"} archiving without comment.
 * - The action is offered only when `detail.actions.delete` is not false (the API computes it false
 *   for a Done task, a task in an active sprint, an archived task): no [data-testid="action-delete"]
 *   otherwise.
 * - Archiving or physical deletion: TASK 175, the detail tells it, never the history:
 *   `detail.actions.delete` is "archive" (the task took part in a sprint, decided by
 *   App\Domain\Task\TaskDeletionRule on the server) or "delete" (physical deletion). The frontend
 *   does not recompute the rule from `history.sprints`.
 * - [data-testid="action-delete"] is the trigger of a ConfirmedAction-like prompt, labelled
 *   « Archiver » (archiving) or « Supprimer » (physical deletion). It only opens
 *   [data-testid="confirm-dialog"] (no request). The dialog lists, in
 *   [data-testid="confirm-dialog-consequence"], exactly consequencesOf('archive' | 'delete',
 *   {taskTitle}) of components/confirm/sensitiveOperations.ts.
 * - Archiving: the dialog has a mandatory comment field [data-testid="task-deletion-comment"]
 *   (textarea); [data-testid="confirm-dialog-confirm"] stays disabled while it is empty or blank.
 *   Confirming sends DELETE /api/tasks/{id} {"comment": <text>} once; then the detail and the
 *   history are reloaded: the archive (comment, author, date) shows in the history and the
 *   action is no longer offered.
 * - Physical deletion: no comment field; confirming sends DELETE /api/tasks/{id} once; the task
 *   is no longer displayed and [data-testid="task-deleted"] says it was deleted.
 * - [data-testid="confirm-dialog-cancel"] closes without any request.
 * - Refusal (UI bypassed, stale page): the API message is shown in
 *   [data-testid="confirmed-action-error"], the task is still displayed.
 */

type Json = Record<string, unknown>

interface Call {
  method: string
  url: string
  body: unknown
}

const TASK_ID = 7
const TITLE = 'Fix the login page'

function sprintEntry(sprintId: number, endedAt: string | null = '2026-10-14T08:00:00.000+00:00'): Json {
  return {
    sprint: {
      id: sprintId,
      number: 1,
      name: `Sprint ${sprintId}`,
      team: { id: 1, name: 'Équipe Alpha', archived: false },
      startedAt: '2026-10-01T08:00:00.000+00:00',
      endedAt,
    },
    occurrence: {
      id: sprintId * 10,
      addedAfterStart: false,
      addedAt: '2026-10-01T08:00:00.000+00:00',
      statusAtStart: 'todo',
      statusAtEnd: endedAt === null ? null : 'in_progress',
      plannedStoryPoints: 3,
      initialTotalStoryPoints: 3,
      expectedStatus: 'done',
      typeAtEntry: { id: 50, name: 'Feature' },
      doneStoryPoints: endedAt === null ? null : 0,
      revisedRemainingStoryPoints: endedAt === null ? null : 3,
      revisedTotalStoryPoints: endedAt === null ? null : 3,
    },
    closingComment: null,
    blockages: [],
  }
}

function historyWithSprints(...sprints: Json[]): Json {
  return { ...emptyHistory(TASK_ID), task: { id: TASK_ID, title: TITLE }, sprints }
}

function deletable(outcome: 'archive' | 'delete', overrides: Json = {}): Json {
  return taskDetail(TASK_ID, { title: TITLE, actions: noActions({ delete: outcome }), ...overrides })
}

function deletionCalls(calls: Call[]): Call[] {
  return calls.filter((call) => call.method === 'DELETE' && call.url.split('?')[0] === `/api/tasks/${TASK_ID}`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

function dialog(wrapper: VueWrapper) {
  return wrapper.get('[data-testid="confirm-dialog"]')
}

function consequences(wrapper: VueWrapper): string[] {
  return dialog(wrapper)
    .findAll('[data-testid="confirm-dialog-consequence"]')
    .map((item) => item.text())
}

function confirmButton(wrapper: VueWrapper) {
  return dialog(wrapper).get('[data-testid="confirm-dialog-confirm"]')
}

async function openTask(detail: Json, history?: Json, deletionRefusals: Record<number, { status: number; error: string }> = {}) {
  installAccountBackend()
  const tasks = installTaskBackend({
    details: { [TASK_ID]: detail },
    histories: history === undefined ? {} : { [TASK_ID]: history },
    deletionRefusals,
  })
  const { wrapper, router } = await mountApp(`/tasks/${TASK_ID}`)
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return { wrapper, router, calls: tasks.calls as Call[], backend: tasks.backend }
}

describe('task deletion and archiving (TASK 091)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('availability', () => {
    it('offers no deletion for a Done task', async () => {
      const { wrapper } = await openTask(taskDetail(TASK_ID, { status: 'done', actions: noActions({ delete: false }) }), historyWithSprints(sprintEntry(5)))

      expect(wrapper.find('[data-testid="action-delete"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    })

    it('offers no deletion for a task in an active sprint', async () => {
      const { wrapper } = await openTask(
        taskDetail(TASK_ID, { status: 'in_progress', actions: noActions({ delete: false }) }),
        historyWithSprints(sprintEntry(5), sprintEntry(6, null)),
      )

      expect(wrapper.find('[data-testid="action-delete"]').exists()).toBe(false)
    })

    it('labels the action « Archiver » for a task that took part in a sprint', async () => {
      const { wrapper } = await openTask(deletable('archive'), historyWithSprints(sprintEntry(5)))

      expect(wrapper.get('[data-testid="action-delete"]').text()).toContain('Archiver')
    })

    it('labels the action « Supprimer » for a task that never entered a sprint', async () => {
      const { wrapper } = await openTask(deletable('delete'))

      expect(wrapper.get('[data-testid="action-delete"]').text()).toContain('Supprimer')
      expect(wrapper.get('[data-testid="action-delete"]').text()).not.toContain('Archiver')
    })
  })

  describe('decision of the server (TASK 175)', () => {
    it('archives when the detail says "archive", even if the loaded history lists no sprint', async () => {
      const { wrapper, calls } = await openTask(deletable('archive'))

      expect(wrapper.get('[data-testid="action-delete"]').text()).toContain('Archiver')
      await click(wrapper, 'action-delete')
      expect(consequences(wrapper)).toEqual(consequencesOf('archive', { taskTitle: TITLE }))
      await dialog(wrapper).get('[data-testid="task-deletion-comment"]').setValue('Out of scope')
      await confirmButton(wrapper).trigger('click')
      await flushPromises()

      expect(deletionCalls(calls).map((call) => call.body)).toEqual([{ comment: 'Out of scope', confirmed: true }])
      // Archived: the detail is reloaded and still shown, not announced as deleted.
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-deleted"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="action-delete"]').exists()).toBe(false)
    })

    it('deletes physically when the detail says "delete", even if the loaded history lists a sprint', async () => {
      const { wrapper, calls } = await openTask(deletable('delete'), historyWithSprints(sprintEntry(5)))

      expect(wrapper.get('[data-testid="action-delete"]').text()).toContain('Supprimer')
      await click(wrapper, 'action-delete')
      expect(consequences(wrapper)).toEqual(consequencesOf('delete', { taskTitle: TITLE }))
      expect(dialog(wrapper).find('[data-testid="task-deletion-comment"]').exists()).toBe(false)
      await click(wrapper, 'confirm-dialog-confirm')

      expect(deletionCalls(calls).map((call) => call.body)).toEqual([{ confirmed: true }])
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-deleted"]').exists()).toBe(true)
    })
  })

  describe('archiving a task that took part in a sprint', () => {
    it('opens a dialog announcing a definitive archiving, without any request', async () => {
      const { wrapper, calls } = await openTask(deletable('archive'), historyWithSprints(sprintEntry(5)))

      await click(wrapper, 'action-delete')

      expect(consequences(wrapper)).toEqual(consequencesOf('archive', { taskTitle: TITLE }))
      expect(deletionCalls(calls)).toEqual([])
    })

    it('requires a comment: the confirmation stays disabled while it is empty or blank', async () => {
      const { wrapper, calls } = await openTask(deletable('archive'), historyWithSprints(sprintEntry(5)))
      await click(wrapper, 'action-delete')

      const comment = dialog(wrapper).get('[data-testid="task-deletion-comment"]')
      expect(confirmButton(wrapper).attributes('disabled')).toBeDefined()

      await comment.setValue('   \n ')
      expect(confirmButton(wrapper).attributes('disabled')).toBeDefined()

      await confirmButton(wrapper).trigger('click')
      await flushPromises()
      expect(deletionCalls(calls)).toEqual([])

      await comment.setValue('Abandoned after the review')
      expect(confirmButton(wrapper).attributes('disabled')).toBeUndefined()
    })

    it('archives with the comment once confirmed and shows the archive in the history', async () => {
      const { wrapper, calls } = await openTask(deletable('archive'), historyWithSprints(sprintEntry(5)))
      await click(wrapper, 'action-delete')
      await dialog(wrapper).get('[data-testid="task-deletion-comment"]').setValue('Abandoned after the review')

      await confirmButton(wrapper).trigger('click')
      await flushPromises()

      expect(deletionCalls(calls).map((call) => call.body)).toEqual([{ comment: 'Abandoned after the review', confirmed: true }])
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)

      const archive = wrapper.get('[data-testid="task-history-archived"]')
      expect(archive.text()).toContain('Abandoned after the review')
      expect(archive.text()).toContain(ME.name)
      expect(wrapper.find('[data-testid="action-delete"]').exists()).toBe(false)
    })

    it('sends nothing when cancelled', async () => {
      const { wrapper, calls } = await openTask(deletable('archive'), historyWithSprints(sprintEntry(5)))
      await click(wrapper, 'action-delete')
      await dialog(wrapper).get('[data-testid="task-deletion-comment"]').setValue('Maybe')

      await click(wrapper, 'confirm-dialog-cancel')

      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
      expect(deletionCalls(calls)).toEqual([])
      expect(wrapper.find('[data-testid="task-history-archived"]').exists()).toBe(false)
    })
  })

  describe('physical deletion of a task that never entered a sprint', () => {
    it('opens a dialog announcing a physical deletion, without comment field', async () => {
      const { wrapper, calls } = await openTask(deletable('delete'))

      await click(wrapper, 'action-delete')

      expect(consequences(wrapper)).toEqual(consequencesOf('delete', { taskTitle: TITLE }))
      expect(dialog(wrapper).find('[data-testid="task-deletion-comment"]').exists()).toBe(false)
      expect(confirmButton(wrapper).attributes('disabled')).toBeUndefined()
      expect(deletionCalls(calls)).toEqual([])
    })

    it('deletes the task once confirmed', async () => {
      const { wrapper, calls, backend } = await openTask(deletable('delete'))
      await click(wrapper, 'action-delete')

      await click(wrapper, 'confirm-dialog-confirm')

      expect(deletionCalls(calls)).toHaveLength(1)
      expect(backend.details[TASK_ID]).toBeUndefined()
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-deleted"]').exists()).toBe(true)
    })

    it('sends nothing when cancelled', async () => {
      const { wrapper, calls } = await openTask(deletable('delete'))
      await click(wrapper, 'action-delete')

      await click(wrapper, 'confirm-dialog-cancel')

      expect(deletionCalls(calls)).toEqual([])
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
    })
  })

  describe('refusal by the API (interface bypassed or stale)', () => {
    it('shows the error of a refused deletion and keeps the task', async () => {
      const error = 'A task in an active sprint cannot be deleted.'
      const { wrapper, calls } = await openTask(deletable('delete'), undefined, { [TASK_ID]: { status: 409, error } })
      await click(wrapper, 'action-delete')

      await click(wrapper, 'confirm-dialog-confirm')

      expect(deletionCalls(calls)).toHaveLength(1)
      expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toContain(error)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-deleted"]').exists()).toBe(false)
    })
  })
})

describe('TaskHistory: archive entry (TASK 091)', () => {
  it('shows the archiving comment with its author and its date', () => {
    const wrapper = mount(TaskHistory, {
      props: {
        history: {
          ...historyWithSprints(sprintEntry(5)),
          archive: { archivedAt: ARCHIVED_AT, archivedBy: { id: 3, name: 'Carol', avatar: null }, comment: 'Not needed anymore' },
        } as never,
      },
    })

    const archive = wrapper.get('[data-testid="task-history-archived"]')
    expect(archive.text()).toContain('Not needed anymore')
    expect(archive.text()).toContain('Carol')
    expect(archive.find(`time[datetime="${ARCHIVED_AT}"]`).exists()).toBe(true)
  })
})
