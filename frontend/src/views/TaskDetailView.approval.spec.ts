import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import {
  CAROL,
  ME,
  creatorCannotApproveMessage,
  installTaskBackend,
  noActions,
  taskDetail,
  type FakeTaskBackend,
} from '../testing/fakeTaskBackend'

/**
 * TASK 095: approving and withdrawing an approval from the task detail page (/tasks/:id).
 *
 * API used (TASK 038, see tests/Functional/ApprovalActions/ApprovalActionsApiTest.php):
 * - GET /api/tasks/{id} -> approvals (approvers, deactivated accounts included), approvalCount,
 *   requiredApprovals, readyForWork, actions.approve / actions.withdrawApproval;
 * - POST /api/tasks/{id}/approval -> 200 the task JSON (approvalCount, readyForWork updated; no
 *   detail-only key: no approvals list, no actions) | 409 {"error"} creator / archived task;
 * - DELETE /api/tasks/{id}/approval -> 200 the task JSON | 409 {"error"} archived task.
 *
 * UI contract:
 * - a click on action-approve sends ONE POST /api/tasks/{id}/approval, a click on
 *   action-withdraw-approval ONE DELETE /api/tasks/{id}/approval;
 * - right after, without leaving the page: the counter (task-detail-approval-count), the approvers
 *   (task-detail-approval-<id>), the Ready for work tag (task-detail-ready) and the buttons
 *   (approve <-> withdraw) reflect the new state (from the response and / or a reload of the detail);
 * - the creator never sees action-approve and nothing is sent for him;
 * - a refusal: the API message in a [role="alert"], the detail stays displayed, approvals unchanged.
 */

const DAVE_DEACTIVATED = { id: 4, name: 'Dave', avatar: null }

function setup(backend: Partial<FakeTaskBackend>) {
  installAccountBackend()
  return installTaskBackend(backend)
}

function mutations(calls: Array<{ method: string; url: string }>): string[] {
  return calls.filter((call) => call.method !== 'GET').map((call) => `${call.method} ${call.url}`)
}

function approverIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid^="task-detail-approval-"]')
    .map((item) => item.attributes('data-testid')!)
    .filter((testid) => /^task-detail-approval-\d+$/.test(testid))
    .map((testid) => Number(testid.replace('task-detail-approval-', '')))
}

function count(wrapper: VueWrapper): string {
  return wrapper.get('[data-testid="task-detail-approval-count"]').text().replace(/\s+/g, '')
}

const isReady = (wrapper: VueWrapper): boolean => wrapper.find('[data-testid="task-detail-ready"]').exists()
const has = (wrapper: VueWrapper, testid: string): boolean => wrapper.find(`[data-testid="${testid}"]`).exists()

async function click(wrapper: VueWrapper, testid: string): Promise<void> {
  await wrapper.get(`[data-testid="${testid}"]`).trigger('click')
  await flushPromises()
}

/** A task created by Carol, that Bob (the logged-in developer) has not approved yet. */
function approvable(overrides: Record<string, unknown> = {}) {
  return taskDetail(7, { creator: CAROL, requiredApprovals: 2, actions: noActions({ approve: true }), ...overrides })
}

/** A task created by Carol, already approved by Bob. */
function approvedByMe(overrides: Record<string, unknown> = {}) {
  return taskDetail(7, {
    creator: CAROL,
    requiredApprovals: 2,
    approvals: [{ ...ME }],
    approvalCount: 1,
    actions: noActions({ withdrawApproval: true }),
    ...overrides,
  })
}

describe('approval actions in the task detail page (TASK 095)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('approving', () => {
    it('lets a developer approve a task he did not create, with one POST', async () => {
      const { calls } = setup({ details: { 7: approvable() } })
      const { wrapper } = await mountApp('/tasks/7')
      expect(wrapper.get('[data-testid="action-approve"]').text()).toBe('Approuver')

      await click(wrapper, 'action-approve')

      expect(mutations(calls)).toEqual(['POST /api/tasks/7/approval'])
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('updates the counter and the approvers immediately', async () => {
      setup({ details: { 7: approvable() } })
      const { wrapper } = await mountApp('/tasks/7')
      expect(count(wrapper)).toBe('0/2')

      await click(wrapper, 'action-approve')

      expect(count(wrapper)).toBe('1/2')
      expect(approverIds(wrapper)).toEqual([ME.id])
      expect(wrapper.get(`[data-testid="task-detail-approval-${ME.id}"]`).text()).toContain('Bob')
    })

    it('then offers the withdrawal instead of the approval', async () => {
      setup({ details: { 7: approvable() } })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-approve')

      expect(has(wrapper, 'action-approve')).toBe(false)
      expect(wrapper.get('[data-testid="action-withdraw-approval"]').text()).toBe('Retirer mon approbation')
    })

    it('shows the Ready for work tag as soon as the last required approval is given', async () => {
      setup({ details: { 7: approvable({ approvals: [DAVE_DEACTIVATED], approvalCount: 1, requiredApprovals: 2 }) } })
      const { wrapper } = await mountApp('/tasks/7')
      expect(isReady(wrapper)).toBe(false)

      await click(wrapper, 'action-approve')

      expect(count(wrapper)).toBe('2/2')
      expect(isReady(wrapper)).toBe(true)
      expect(approverIds(wrapper).sort()).toEqual([ME.id, DAVE_DEACTIVATED.id].sort())
    })

    it('shows the API refusal and keeps the approvals unchanged', async () => {
      const error = 'Task #7 is archived: its approvals cannot change.'
      setup({ details: { 7: approvable({ approvals: [DAVE_DEACTIVATED], approvalCount: 1 }) }, approvalRefusals: { 7: { status: 409, error } } })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-approve')

      expect(wrapper.get('[role="alert"]').text()).toContain(error)
      expect(has(wrapper, 'task-detail')).toBe(true)
      expect(count(wrapper)).toBe('1/2')
      expect(approverIds(wrapper)).toEqual([DAVE_DEACTIVATED.id])
    })
  })

  describe('the creator', () => {
    it('does not see the approve button and sends nothing', async () => {
      const { calls } = setup({
        details: { 7: taskDetail(7, { creator: { ...ME }, approvals: [DAVE_DEACTIVATED], approvalCount: 1, actions: noActions({ edit: true }) }) },
      })
      const { wrapper } = await mountApp('/tasks/7')

      expect(has(wrapper, 'task-detail')).toBe(true)
      expect(has(wrapper, 'action-approve')).toBe(false)
      expect(has(wrapper, 'action-withdraw-approval')).toBe(false)
      expect(mutations(calls)).toEqual([])
    })

    it('is refused by the backend if he tries anyway (fake contract)', async () => {
      setup({ details: { 7: taskDetail(7, { creator: { ...ME } }) } })

      const response = await fetch('/api/tasks/7/approval', { method: 'POST', headers: { Accept: 'application/json' } })

      expect(response.status).toBe(409)
      expect(await response.json()).toEqual({ error: creatorCannotApproveMessage(7) })
    })
  })

  describe('withdrawing', () => {
    it('lets a developer withdraw his own approval, with one DELETE', async () => {
      const { calls } = setup({ details: { 7: approvedByMe() } })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-withdraw-approval')

      expect(mutations(calls)).toEqual(['DELETE /api/tasks/7/approval'])
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('updates the counter and the approvers immediately, the others are kept', async () => {
      setup({ details: { 7: approvedByMe({ approvals: [DAVE_DEACTIVATED, { ...ME }], approvalCount: 2, requiredApprovals: 3 }) } })
      const { wrapper } = await mountApp('/tasks/7')
      expect(count(wrapper)).toBe('2/3')

      await click(wrapper, 'action-withdraw-approval')

      expect(count(wrapper)).toBe('1/3')
      expect(approverIds(wrapper)).toEqual([DAVE_DEACTIVATED.id])
      expect(wrapper.get(`[data-testid="task-detail-approval-${DAVE_DEACTIVATED.id}"]`).text()).toContain('Dave')
    })

    it('then offers the approval again', async () => {
      setup({ details: { 7: approvedByMe() } })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-withdraw-approval')

      expect(has(wrapper, 'action-withdraw-approval')).toBe(false)
      expect(wrapper.get('[data-testid="action-approve"]').text()).toBe('Approuver')
    })

    it('removes the Ready for work tag when the task no longer has enough approvals', async () => {
      setup({
        details: { 7: approvedByMe({ approvals: [DAVE_DEACTIVATED, { ...ME }], approvalCount: 2, requiredApprovals: 2, readyForWork: true }) },
      })
      const { wrapper } = await mountApp('/tasks/7')
      expect(isReady(wrapper)).toBe(true)

      await click(wrapper, 'action-withdraw-approval')

      expect(count(wrapper)).toBe('1/2')
      expect(isReady(wrapper)).toBe(false)
    })

    it('shows the API refusal and keeps the approval', async () => {
      const error = 'Task #7 is archived: its approvals cannot change.'
      setup({ details: { 7: approvedByMe() }, approvalRefusals: { 7: { status: 409, error } } })
      const { wrapper } = await mountApp('/tasks/7')

      await click(wrapper, 'action-withdraw-approval')

      expect(wrapper.get('[role="alert"]').text()).toContain(error)
      expect(count(wrapper)).toBe('1/2')
      expect(approverIds(wrapper)).toEqual([ME.id])
    })
  })

  it('approves, withdraws and approves again in the same page', async () => {
    const { calls } = setup({ details: { 7: approvable({ approvals: [DAVE_DEACTIVATED], approvalCount: 1 }) } })
    const { wrapper } = await mountApp('/tasks/7')

    await click(wrapper, 'action-approve')
    expect(count(wrapper)).toBe('2/2')
    expect(isReady(wrapper)).toBe(true)

    await click(wrapper, 'action-withdraw-approval')
    expect(count(wrapper)).toBe('1/2')
    expect(isReady(wrapper)).toBe(false)

    await click(wrapper, 'action-approve')
    expect(count(wrapper)).toBe('2/2')
    expect(isReady(wrapper)).toBe(true)

    expect(mutations(calls)).toEqual(['POST /api/tasks/7/approval', 'DELETE /api/tasks/7/approval', 'POST /api/tasks/7/approval'])
  })
})
