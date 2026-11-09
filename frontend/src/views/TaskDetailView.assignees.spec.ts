import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, ME, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 089: the assignments in the task detail page (/tasks/:id).
 *
 * API used (TASK 033, see tests/Functional/TaskAssignment/TaskAssignmentApiTest.php):
 * - POST   /api/tasks/{id}/assignees/me            -> 200 the task JSON: the logged-in developer only
 *   assigns HIMSELF (there is no route assigning someone else);
 * - DELETE /api/tasks/{id}/assignees/{developerId} -> 200 the task JSON: any assignee is removed;
 * - business refusals: 409 {"error"} (blocked task), 403 {"error"} (deactivated actor), 404 {"error"}.
 * The responses are the task JSON (TaskView), WITHOUT the detail-only keys (actions, approvals...):
 * the page keeps the actions it already has and shows the new assignees.
 *
 * UI contract (on top of the TaskDetailView.spec.ts / TaskDetail.spec.ts contract):
 * - task-detail-assignee-<id>: one item per assignee, in the API order, with the name and, when the
 *   avatar is not null, an <img> whose src is the avatar URL. Deactivated developers stay listed
 *   like the others (the API does not flag them).
 * - action-assign: the "M'assigner" button (actions.assign), which calls POST .../assignees/me once;
 *   the current developer (GET /api/me) then appears in the list. Not available (absent or disabled)
 *   when he is already assigned, nor when actions.assign is false.
 * - task-detail-unassign-<id>: the remove button of each assignee (himself, another developer, a
 *   deactivated one), shown when actions.assign is true; it calls DELETE .../assignees/<id> once
 *   and the assignee disappears from the list. Absent or disabled when actions.assign is false.
 * - A refusal of the API: its message in a [role="alert"], the detail stays displayed and the
 *   assignees are unchanged.
 * - Nobody else than the current developer is ever offered for a new assignment: the page only
 *   sends POST .../assignees/me, and a deactivated assignee appears only in the assignee list.
 */

const DEACTIVATED = { id: 4, name: 'Dave (deactivated)', avatar: '/api/developers/4/avatar?v=abc123' }
const ERIN = { id: 5, name: 'Erin', avatar: '/api/developers/5/avatar?v=def456' }

function available(wrapper: VueWrapper, testId: string): boolean {
  const button = wrapper.find(`[data-testid="${testId}"]`)
  return button.exists() && button.attributes('disabled') === undefined
}

function assigneeIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid^="task-detail-assignee-"]')
    .map((item) => Number(item.attributes('data-testid')!.replace('task-detail-assignee-', '')))
}

function mutations(calls: Array<{ method: string; url: string }>) {
  return calls.filter((call) => call.method !== 'GET').map((call) => `${call.method} ${call.url}`)
}

describe('task assignments in the task detail page (TASK 089)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('display', () => {
    it('shows several assignees in the API order, with their name and their avatar', async () => {
      installAccountBackend()
      installTaskBackend({
        details: { 7: taskDetail(7, { assignees: [ERIN, CAROL, DEACTIVATED], actions: noActions({ assign: true }) }) },
      })

      const { wrapper } = await mountApp('/tasks/7')

      expect(assigneeIds(wrapper)).toEqual([5, 3, 4])
      expect(wrapper.get('[data-testid="task-detail-assignee-5"]').text()).toContain('Erin')
      expect(wrapper.get('[data-testid="task-detail-assignee-5"] img').attributes('src')).toBe('/api/developers/5/avatar?v=def456')
      expect(wrapper.get('[data-testid="task-detail-assignee-3"]').text()).toContain('Carol')
    })

    it('keeps showing a deactivated assignee with his name and his avatar', async () => {
      installAccountBackend()
      installTaskBackend({ details: { 7: taskDetail(7, { assignees: [DEACTIVATED], actions: noActions({ assign: true }) }) } })

      const { wrapper } = await mountApp('/tasks/7')

      const item = wrapper.get('[data-testid="task-detail-assignee-4"]')
      expect(item.text()).toContain('Dave (deactivated)')
      expect(item.get('img').attributes('src')).toBe('/api/developers/4/avatar?v=abc123')
    })
  })

  describe('assigning himself', () => {
    it('offers "M\'assigner", which assigns the current developer after the existing assignees', async () => {
      installAccountBackend()
      const { calls } = installTaskBackend({
        details: {
          7: taskDetail(7, {
            assignees: [CAROL],
            // The creator cannot approve his own task: he must not be the current developer (id 1).
            creator: { id: 2, name: 'Zoe', avatar: null },
            actions: noActions({ assign: true, approve: true }),
          }),
        },
      })
      const { wrapper } = await mountApp('/tasks/7')

      const button = wrapper.get('[data-testid="action-assign"]')
      expect(button.text()).toContain("M'assigner")
      await button.trigger('click')
      await flushPromises()

      expect(mutations(calls)).toEqual(['POST /api/tasks/7/assignees/me'])
      expect(assigneeIds(wrapper)).toEqual([3, ME.id])
      expect(wrapper.get(`[data-testid="task-detail-assignee-${ME.id}"]`).text()).toContain('Bob')
      // The actions of the detail are kept although the response has none.
      expect(available(wrapper, 'action-approve')).toBe(true)
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('does not offer "M\'assigner" to a developer already assigned', async () => {
      installAccountBackend()
      installTaskBackend({ details: { 7: taskDetail(7, { assignees: [CAROL, ME], actions: noActions({ assign: true }) }) } })

      const { wrapper } = await mountApp('/tasks/7')

      expect(available(wrapper, 'action-assign')).toBe(false)
    })

    it('does not offer to assign anybody else, a deactivated developer included', async () => {
      installAccountBackend()
      const { calls } = installTaskBackend({
        details: { 7: taskDetail(7, { assignees: [DEACTIVATED], actions: noActions({ assign: true }) }) },
      })
      const { wrapper } = await mountApp('/tasks/7')

      await wrapper.get('[data-testid="action-assign"]').trigger('click')
      await flushPromises()

      expect(mutations(calls)).toEqual(['POST /api/tasks/7/assignees/me'])
      const detail = wrapper.get('[data-testid="task-detail"]')
      expect(detail.text().split('Dave (deactivated)')).toHaveLength(2)
      expect(wrapper.get('[data-testid="task-detail-assignees"]').text()).toContain('Dave (deactivated)')
    })
  })

  describe('removing an assignee', () => {
    it.each([
      ['another developer', CAROL.id, [ME.id, DEACTIVATED.id]],
      ['himself', ME.id, [CAROL.id, DEACTIVATED.id]],
      ['a deactivated developer', DEACTIVATED.id, [CAROL.id, ME.id]],
    ])('removes %s', async (_label, removedId, remaining) => {
      installAccountBackend()
      const { calls } = installTaskBackend({
        details: { 7: taskDetail(7, { assignees: [CAROL, ME, DEACTIVATED], actions: noActions({ assign: true }) }) },
      })
      const { wrapper } = await mountApp('/tasks/7')
      for (const id of [CAROL.id, ME.id, DEACTIVATED.id]) {
        expect(available(wrapper, `task-detail-unassign-${id}`), `remove ${id}`).toBe(true)
      }

      await wrapper.get(`[data-testid="task-detail-unassign-${removedId}"]`).trigger('click')
      await flushPromises()

      expect(mutations(calls)).toEqual([`DELETE /api/tasks/7/assignees/${removedId}`])
      expect(assigneeIds(wrapper)).toEqual(remaining)
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('offers "M\'assigner" again once the current developer removed himself', async () => {
      installAccountBackend()
      installTaskBackend({ details: { 7: taskDetail(7, { assignees: [ME], actions: noActions({ assign: true }) }) } })
      const { wrapper } = await mountApp('/tasks/7')
      expect(available(wrapper, 'action-assign')).toBe(false)

      await wrapper.get(`[data-testid="task-detail-unassign-${ME.id}"]`).trigger('click')
      await flushPromises()

      expect(assigneeIds(wrapper)).toEqual([])
      expect(available(wrapper, 'action-assign')).toBe(true)
    })
  })

  describe('business refusals', () => {
    it('offers no assignment change when the API forbids it (blocked task)', async () => {
      installAccountBackend()
      installTaskBackend({
        details: { 7: taskDetail(7, { blocked: true, assignees: [CAROL], actions: noActions({ assign: false, unblock: true }) }) },
      })

      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.get('[data-testid="task-detail-assignee-3"]').text()).toContain('Carol')
      expect(available(wrapper, 'action-assign')).toBe(false)
      expect(available(wrapper, 'task-detail-unassign-3')).toBe(false)
    })

    it.each([
      ['self-assignment', 'action-assign', 409, 'Task "Task 7" is blocked: its assignees cannot change until it is unblocked.'],
      ['removal', 'task-detail-unassign-3', 409, 'Task "Task 7" is blocked: its assignees cannot change until it is unblocked.'],
      ['self-assignment', 'action-assign', 403, 'Developer 1 is deactivated.'],
    ])('shows the explicit message of a refused %s (%s, HTTP %s) and keeps the assignees', async (_label, testId, status, error) => {
      installAccountBackend()
      installTaskBackend({
        details: { 7: taskDetail(7, { assignees: [CAROL], actions: noActions({ assign: true }) }) },
        assignmentRefusals: { 7: { status, error } },
      })
      const { wrapper } = await mountApp('/tasks/7')

      await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
      await flushPromises()

      const alert = wrapper.find('[role="alert"]')
      expect(alert.exists()).toBe(true)
      expect(alert.text()).toContain(error)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(assigneeIds(wrapper)).toEqual([3])
    })

    it('clears the refusal message after a successful change', async () => {
      installAccountBackend()
      const { backend } = installTaskBackend({
        details: { 7: taskDetail(7, { assignees: [CAROL], actions: noActions({ assign: true }) }) },
        assignmentRefusals: { 7: { status: 409, error: 'Task "Task 7" is blocked: its assignees cannot change until it is unblocked.' } },
      })
      const { wrapper } = await mountApp('/tasks/7')
      await wrapper.get('[data-testid="action-assign"]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[role="alert"]').exists()).toBe(true)

      delete backend.assignmentRefusals[7]
      await wrapper.get('[data-testid="action-assign"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(assigneeIds(wrapper)).toEqual([3, ME.id])
    })
  })
})
