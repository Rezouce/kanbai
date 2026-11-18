import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, ME, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { BLOCKED_AT, blockingActions, installBlockingBackend, type FakeBlockingBackend } from '../testing/fakeBlockingBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 098: blocking and unblocking from the task detail page (/tasks/:id).
 *
 * API used (TASK 041 / 042 / 043, see testing/fakeBlockingBackend.ts):
 * - POST /api/tasks/{id}/block {"comment"} -> 200 the task JSON | 422 blank comment | 409 Done /
 *   outside the active sprint / already blocked;
 * - POST /api/tasks/{id}/unblock {"assignment": null | "self" | "replace_first"} -> 200 the task
 *   JSON | 409 {"code": "assignment_choice_required", "options"} | 409 {"code": "task_not_blocked"}.
 * - GET /api/tasks/{id} actions.block / actions.unblock say whether the actions are offered
 *   (blocking: not blocked, in the active sprint, not Done).
 *
 * UI contract:
 * - Blocking: [data-testid="action-block"] (only when actions.block) is the trigger of a
 *   ConfirmedAction prompt: it opens [data-testid="confirm-dialog"] without any request, listing
 *   consequencesOf('block', {taskTitle}) in [data-testid="confirm-dialog-consequence"], with a
 *   mandatory comment textarea [data-testid="task-block-comment"].
 *   [data-testid="confirm-dialog-confirm"] stays disabled while the comment is empty or blank.
 *   Confirming sends ONE POST /api/tasks/{id}/block {"comment": <text>}; then the detail and the
 *   history are reloaded. [data-testid="confirm-dialog-cancel"] closes without any request.
 *   A refusal shows the API message in [data-testid="confirmed-action-error"].
 * - While blocked: the blocking replaces the status visually ([data-testid="task-detail-status"]
 *   reads "Blocked", not the status label) and no status button (action-status-*), no
 *   [data-testid="action-assign"] and no unassign button (task-detail-unassign-*) are shown.
 *   The blocking comment is shown in the detail (task-detail-blockage-<id>) and in the history
 *   (task-history-blockage-<id>).
 * - Unblocking: [data-testid="action-unblock"] (only when actions.unblock) opens
 *   [data-testid="unblock-dialog"] (role="dialog") without any request:
 *   - current developer assigned: a simple unblocking, [data-testid="unblock-confirm"], which sends
 *     POST /api/tasks/{id}/unblock without choice (no body, or "assignment" null); no choice button;
 *   - otherwise three choices: [data-testid="unblock-choice-self"] « M'assigner »
 *     (assignment "self"), [data-testid="unblock-choice-replace_first"] « Remplacer le premier
 *     assigné » (assignment "replace_first", only when the task has assignees) and
 *     [data-testid="unblock-cancel"] « Annuler » (closes the dialog, no request);
 *   - with several assignees, [data-testid="unblock-replace-note"] says that only the first
 *     assignee (named) is replaced.
 *   After the unblocking the dialog closes, the detail and the history are reloaded: the task shows
 *   its status of before the blocking again, with the new assignees.
 *   A 409 assignment_choice_required (stale page: the developer was unassigned meanwhile) shows the
 *   choices; any other refusal shows the API message in a [role="alert"], the detail stays shown.
 */

const DAVE = { id: 4, name: 'Dave', avatar: null }
const ERIN = { id: 5, name: 'Erin', avatar: null }

type Json = Record<string, unknown>

function blockageOf(id: number, comment: string): Json {
  return { id, comment, blockedAt: BLOCKED_AT, blockedBy: CAROL, unblockedAt: null, unblockedBy: null }
}

/** A task of the active sprint (unless told otherwise), actions computed from its state. */
function task(id: number, status: string, options: { blocked?: boolean; assignees?: unknown[]; inActiveSprint?: boolean; blockages?: Json[] } = {}) {
  const { blocked = false, assignees = [], inActiveSprint = true, blockages = [] } = options
  return taskDetail(id, {
    title: `Task ${id}`,
    status,
    blocked,
    assignees,
    blockages,
    actions: noActions(blockingActions(status, blocked, inActiveSprint)),
  })
}

function setup(details: Json[], options: { inActiveSprint?: boolean } & Partial<FakeBlockingBackend> = {}) {
  const { inActiveSprint = true, ...blocking } = options
  installAccountBackend()
  const tasks = installTaskBackend({
    details: Object.fromEntries(details.map((d) => [d.id as number, d])),
    activeSprintTaskIds: inActiveSprint ? details.map((d) => d.id as number) : [],
  })
  const fake = installBlockingBackend(tasks.backend, blocking)
  return { tasks, blocking: fake }
}

function assigneeIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid^="task-detail-assignee-"]')
    .map((item) => Number(item.attributes('data-testid')!.replace('task-detail-assignee-', '')))
}

function statusButtons(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid^="action-status-"]').map((b) => b.attributes('data-testid')!)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

async function openBlockDialog(wrapper: VueWrapper): Promise<void> {
  await click(wrapper, 'action-block')
  expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)
}

function confirmDisabled(wrapper: VueWrapper): boolean {
  return wrapper.get('[data-testid="confirm-dialog-confirm"]').attributes('disabled') !== undefined
}

describe('blocking and unblocking in the task detail page (TASK 098)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('blocking', () => {
    it.each(['todo', 'in_progress'])('blocks a %s task of the active sprint with a mandatory comment', async (status) => {
      const { blocking } = setup([task(7, status, { assignees: [CAROL] })])
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)
      expect(blocking.calls).toEqual([])
      await wrapper.get('[data-testid="task-block-comment"]').setValue('Waiting for the API key')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(blocking.calls).toEqual([{ method: 'POST', url: '/api/tasks/7/block', body: { comment: 'Waiting for the API key' } }])
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="action-block"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="action-unblock"]').exists()).toBe(true)
    })

    it('lists the consequences of the blocking in the dialog', async () => {
      setup([task(7, 'in_progress', { assignees: [CAROL] })])
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)

      expect(wrapper.findAll('[data-testid="confirm-dialog-consequence"]').map((c) => c.text())).toEqual(
        consequencesOf('block', { taskTitle: 'Task 7' }),
      )
    })

    it('keeps the confirmation disabled while the comment is empty or blank', async () => {
      const { blocking } = setup([task(7, 'todo')])
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)
      expect(confirmDisabled(wrapper)).toBe(true)

      await wrapper.get('[data-testid="task-block-comment"]').setValue('   \n ')
      expect(confirmDisabled(wrapper)).toBe(true)
      await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
      await flushPromises()
      expect(blocking.calls).toEqual([])

      await wrapper.get('[data-testid="task-block-comment"]').setValue('Waiting for the design')
      expect(confirmDisabled(wrapper)).toBe(false)
    })

    it('cancels without any request and keeps the task unblocked', async () => {
      const { blocking } = setup([task(7, 'todo')])
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)
      await wrapper.get('[data-testid="task-block-comment"]').setValue('Not now')
      await click(wrapper, 'confirm-dialog-cancel')

      expect(blocking.calls).toEqual([])
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(false)
    })

    it('starts every opening of the dialog with an empty comment', async () => {
      setup([task(7, 'todo')])
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)
      await wrapper.get('[data-testid="task-block-comment"]').setValue('Draft')
      await click(wrapper, 'confirm-dialog-cancel')
      await openBlockDialog(wrapper)

      expect((wrapper.get('[data-testid="task-block-comment"]').element as HTMLTextAreaElement).value).toBe('')
      expect(confirmDisabled(wrapper)).toBe(true)
    })

    it('does not offer the blocking of a Done task', async () => {
      setup([task(7, 'done', { assignees: [CAROL] })])
      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="action-block"]').exists()).toBe(false)
    })

    it('does not offer the blocking of a task outside an active sprint', async () => {
      setup([task(7, 'todo', { inActiveSprint: false })], { inActiveSprint: false })
      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.find('[data-testid="action-block"]').exists()).toBe(false)
    })

    it('shows the API refusal in the dialog and keeps the task unblocked', async () => {
      setup([task(7, 'todo')], { blockRefusals: { 7: { status: 409, error: 'Task "Task 7" is already blocked.' } } })
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)
      await wrapper.get('[data-testid="task-block-comment"]').setValue('Late')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toContain('Task "Task 7" is already blocked.')
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(false)
    })
  })

  describe('a blocked task', () => {
    it('replaces the status by the blocking and hides the status and assignment actions', async () => {
      setup([task(7, 'in_progress', { assignees: [CAROL] })])
      const { wrapper } = await mountApp('/tasks/7')
      expect(statusButtons(wrapper).length).toBeGreaterThan(0)
      expect(wrapper.find('[data-testid="action-assign"]').exists()).toBe(true)

      await openBlockDialog(wrapper)
      await wrapper.get('[data-testid="task-block-comment"]').setValue('Waiting for the API key')
      await click(wrapper, 'confirm-dialog-confirm')

      const status = wrapper.get('[data-testid="task-detail-status"]').text()
      expect(status).toContain('Blocked')
      expect(status).not.toContain('In progress')
      expect(statusButtons(wrapper)).toEqual([])
      expect(wrapper.find('[data-testid="action-assign"]').exists()).toBe(false)
      expect(wrapper.find(`[data-testid="task-detail-unassign-${CAROL.id}"]`).exists()).toBe(false)
    })

    it('shows the blocking comment in the detail and in the history', async () => {
      setup([task(7, 'todo')])
      const { wrapper } = await mountApp('/tasks/7')

      await openBlockDialog(wrapper)
      await wrapper.get('[data-testid="task-block-comment"]').setValue('Waiting for the API key')
      await click(wrapper, 'confirm-dialog-confirm')

      const inDetail = wrapper.findAll('[data-testid^="task-detail-blockage-"]').filter((b) => b.text().includes('Waiting for the API key'))
      expect(inDetail.length).toBeGreaterThan(0)
      const inHistory = wrapper.findAll('[data-testid^="task-history-blockage-"]').filter((b) => b.text().includes('Waiting for the API key'))
      expect(inHistory.length).toBeGreaterThan(0)
    })

    it('shows "Blocked" instead of the status of a task loaded blocked', async () => {
      setup([task(7, 'todo', { blocked: true, assignees: [ME], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      const status = wrapper.get('[data-testid="task-detail-status"]').text()
      expect(status).toContain('Blocked')
      expect(status).not.toContain('To do')
      expect(wrapper.get('[data-testid="task-detail-blockage-30"]').text()).toContain('Server down')
    })
  })

  describe('unblocking by an assignee', () => {
    it('offers the simple unblocking, without the three choices', async () => {
      const { blocking } = setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL, ME], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')

      expect(blocking.calls).toEqual([])
      expect(wrapper.find('[data-testid="unblock-dialog"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="unblock-confirm"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="unblock-choice-self"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="unblock-choice-replace_first"]').exists()).toBe(false)
    })

    it('names the task in the consequences of the unblocking (TASK 189)', async () => {
      setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL, ME], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')

      const consequences = wrapper.get('[data-testid="unblock-consequences"]').text()
      expect(consequences).toContain('La tâche « Task 7 » sera débloquée.')
      expect(consequences).not.toContain('cette tâche')
    })

    it('unblocks without choice and restores the status of before the blocking', async () => {
      const { blocking } = setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL, ME], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')
      await click(wrapper, 'unblock-confirm')

      expect(blocking.calls).toHaveLength(1)
      expect(blocking.calls[0].method).toBe('POST')
      expect(blocking.calls[0].url).toBe('/api/tasks/7/unblock')
      expect((blocking.calls[0].body as { assignment?: unknown } | undefined)?.assignment ?? null).toBeNull()
      expect(wrapper.find('[data-testid="unblock-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('In progress')
      expect(assigneeIds(wrapper)).toEqual([CAROL.id, ME.id])
      expect(wrapper.find('[data-testid="task-detail-blockage-unblocked-30"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="action-block"]').exists()).toBe(true)
      expect(statusButtons(wrapper).length).toBeGreaterThan(0)
    })
  })

  describe('unblocking by a developer who is not assigned', () => {
    it('shows the three choices', async () => {
      const { blocking } = setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')

      expect(blocking.calls).toEqual([])
      expect(wrapper.find('[data-testid="unblock-dialog"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="unblock-choice-self"]').text()).toContain("M'assigner")
      expect(wrapper.get('[data-testid="unblock-choice-replace_first"]').text()).toContain('Remplacer le premier assigné')
      expect(wrapper.get('[data-testid="unblock-cancel"]').text()).toContain('Annuler')
      expect(wrapper.find('[data-testid="unblock-confirm"]').exists()).toBe(false)
    })

    it('cancels without any request and keeps the task blocked', async () => {
      const { blocking } = setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')
      await click(wrapper, 'unblock-cancel')

      expect(blocking.calls).toEqual([])
      expect(wrapper.find('[data-testid="unblock-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(true)
      expect(assigneeIds(wrapper)).toEqual([CAROL.id])
    })

    it('« M\'assigner » assigns the developer after the others and unblocks', async () => {
      const { blocking } = setup([task(7, 'todo', { blocked: true, assignees: [CAROL, DAVE], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')
      await click(wrapper, 'unblock-choice-self')

      expect(blocking.calls).toEqual([{ method: 'POST', url: '/api/tasks/7/unblock', body: { assignment: 'self' } }])
      expect(wrapper.find('[data-testid="unblock-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('To do')
      expect(assigneeIds(wrapper)).toEqual([CAROL.id, DAVE.id, ME.id])
    })

    it('« Remplacer le premier assigné » only replaces the first assignee and keeps the others', async () => {
      const { blocking } = setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL, DAVE, ERIN], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')
      await click(wrapper, 'unblock-choice-replace_first')

      expect(blocking.calls).toEqual([{ method: 'POST', url: '/api/tasks/7/unblock', body: { assignment: 'replace_first' } }])
      // TASK 194: the caller takes the place of the first assignee.
      expect(assigneeIds(wrapper)).toEqual([ME.id, DAVE.id, ERIN.id])
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('In progress')
    })

    it('says that only the first assignee is replaced when the task has several', async () => {
      setup([task(7, 'in_progress', { blocked: true, assignees: [CAROL, DAVE], blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')

      const note = wrapper.get('[data-testid="unblock-replace-note"]').text()
      expect(note).toContain('Carol')
      expect(note).toMatch(/premier/i)
    })

    it('only offers « M\'assigner » and « Annuler » on a task without assignee', async () => {
      setup([task(7, 'todo', { blocked: true, blockages: [blockageOf(30, 'Server down')] })])
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')

      expect(wrapper.find('[data-testid="unblock-choice-self"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="unblock-cancel"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="unblock-choice-replace_first"]').exists()).toBe(false)
    })
  })

  describe('unblocking refusals', () => {
    it('shows the choices when the API asks for one (the developer was unassigned meanwhile)', async () => {
      const { blocking } = setup([task(7, 'in_progress', { blocked: true, assignees: [ME], blockages: [blockageOf(30, 'Server down')] })], {
        unblockRefusals: {
          7: { status: 409, error: 'You are not assigned.', code: 'assignment_choice_required', options: ['self', 'replace_first'] },
        },
      })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')
      await click(wrapper, 'unblock-confirm')

      expect(blocking.calls).toHaveLength(1)
      expect(wrapper.find('[data-testid="unblock-dialog"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="unblock-choice-self"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(true)
    })

    it('shows the API message of any other refusal and keeps the detail', async () => {
      setup([task(7, 'in_progress', { blocked: true, assignees: [ME], blockages: [blockageOf(30, 'Server down')] })], {
        unblockRefusals: { 7: { status: 409, error: 'Task "Task 7" is not blocked.', code: 'task_not_blocked' } },
      })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-unblock')
      await click(wrapper, 'unblock-confirm')

      expect(wrapper.get('[role="alert"]').text()).toContain('Task "Task 7" is not blocked.')
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
    })
  })

  it('blocks then unblocks: the task finds its status back and keeps the blocking cycle in its history', async () => {
    setup([task(7, 'in_progress', { assignees: [ME] })])
    const { wrapper } = await mountApp('/tasks/7')

    await openBlockDialog(wrapper)
    await wrapper.get('[data-testid="task-block-comment"]').setValue('Waiting for the API key')
    await click(wrapper, 'confirm-dialog-confirm')
    expect(wrapper.get('[data-testid="task-detail-status"]').text()).toContain('Blocked')

    await click(wrapper, 'action-unblock')
    await click(wrapper, 'unblock-confirm')

    expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('In progress')
    const cycles = wrapper.findAll('[data-testid^="task-history-blockage-"]')
    expect(cycles.length).toBeGreaterThan(0)
    expect(cycles.some((c) => c.text().includes('Waiting for the API key'))).toBe(true)
    expect(wrapper.findAll('[data-testid^="task-detail-blockage-unblocked-"]').length).toBe(1)
  })
})
