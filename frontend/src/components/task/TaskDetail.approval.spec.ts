import { describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import TaskDetail from './TaskDetail.vue'
import { emptyHistory, noActions, taskDetail } from '../../testing/fakeTaskBackend'

/**
 * TASK 095: the approval buttons and the approvals block of TaskDetail.vue.
 *
 * UI contract:
 * - action-approve: button « Approuver », rendered only when `actions.approve` is true AND the
 *   current developer (prop currentDeveloperId) is not the creator of the task; a click emits
 *   `action` with "approve".
 * - action-withdraw-approval: button « Retirer mon approbation », rendered only when
 *   `actions.withdrawApproval` is true (the current developer approved the task); a click emits
 *   `action` with "withdraw-approval".
 * - task-detail-approval-count: "<approvalCount> / <requiredApprovals>" (obtained / required).
 * - task-detail-approval-<id>: one entry per approver with the name, deactivated accounts included
 *   (the API lists them, they still count).
 * - task-detail-ready: the Ready for work tag, only when readyForWork.
 */

const CREATOR = { id: 3, name: 'Carol', avatar: null }
const ME_ID = 1
const DAVE_DEACTIVATED = { id: 4, name: 'Dave (désactivé)', avatar: null }
const EVE = { id: 5, name: 'Eve', avatar: null }

function mountDetail(overrides: Record<string, unknown> = {}, currentDeveloperId: number | null = ME_ID): VueWrapper {
  return mount(TaskDetail, {
    props: {
      detail: taskDetail(7, { creator: CREATOR, ...overrides }) as never,
      history: emptyHistory(7) as never,
      currentDeveloperId,
    },
  })
}

describe('TaskDetail: approval actions (TASK 095)', () => {
  describe('approve button', () => {
    it('shows « Approuver » to a developer who is not the creator', () => {
      const wrapper = mountDetail({ actions: noActions({ approve: true }) })

      const button = wrapper.get('[data-testid="action-approve"]')
      expect(button.text()).toBe('Approuver')
      expect((button.element as HTMLButtonElement).disabled).toBe(false)
    })

    it('emits the approve action on click', async () => {
      const wrapper = mountDetail({ actions: noActions({ approve: true }) })

      await wrapper.get('[data-testid="action-approve"]').trigger('click')

      expect(wrapper.emitted('action')).toEqual([['approve']])
    })

    it('is hidden from the creator (the API does not offer it)', () => {
      const wrapper = mountDetail({ creator: { id: ME_ID, name: 'Bob', avatar: null }, actions: noActions({ approve: false }) })

      expect(wrapper.find('[data-testid="action-approve"]').exists()).toBe(false)
    })

    it('is hidden from the creator even if the actions said otherwise', () => {
      const wrapper = mountDetail({ creator: { id: ME_ID, name: 'Bob', avatar: null }, actions: noActions({ approve: true }) })

      expect(wrapper.find('[data-testid="action-approve"]').exists()).toBe(false)
    })

    it('is hidden once the developer approved (the API offers the withdrawal instead)', () => {
      const wrapper = mountDetail({
        approvals: [{ id: ME_ID, name: 'Bob', avatar: null }],
        approvalCount: 1,
        actions: noActions({ approve: false, withdrawApproval: true }),
      })

      expect(wrapper.find('[data-testid="action-approve"]').exists()).toBe(false)
    })
  })

  describe('withdraw button', () => {
    it('shows « Retirer mon approbation » to a developer who approved', () => {
      const wrapper = mountDetail({
        approvals: [{ id: ME_ID, name: 'Bob', avatar: null }],
        approvalCount: 1,
        actions: noActions({ withdrawApproval: true }),
      })

      const button = wrapper.get('[data-testid="action-withdraw-approval"]')
      expect(button.text()).toBe('Retirer mon approbation')
      expect((button.element as HTMLButtonElement).disabled).toBe(false)
    })

    it('emits the withdraw-approval action on click', async () => {
      const wrapper = mountDetail({
        approvals: [{ id: ME_ID, name: 'Bob', avatar: null }],
        approvalCount: 1,
        actions: noActions({ withdrawApproval: true }),
      })

      await wrapper.get('[data-testid="action-withdraw-approval"]').trigger('click')

      expect(wrapper.emitted('action')).toEqual([['withdraw-approval']])
    })

    it('is hidden from a developer who did not approve', () => {
      const wrapper = mountDetail({ approvals: [EVE], approvalCount: 1, actions: noActions({ approve: true }) })

      expect(wrapper.find('[data-testid="action-withdraw-approval"]').exists()).toBe(false)
    })

    it('is hidden from the creator', () => {
      const wrapper = mountDetail({ creator: { id: ME_ID, name: 'Bob', avatar: null }, approvals: [EVE], approvalCount: 1 })

      expect(wrapper.find('[data-testid="action-withdraw-approval"]').exists()).toBe(false)
    })
  })

  describe('approvals block', () => {
    it('shows the obtained and the required approvals', () => {
      const wrapper = mountDetail({ approvals: [EVE], approvalCount: 1, requiredApprovals: 3 })

      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toMatch(/^\s*1\s*\/\s*3\s*$/)
    })

    it('lists the approvers by name, deactivated accounts included and counted', () => {
      const wrapper = mountDetail({ approvals: [DAVE_DEACTIVATED, EVE], approvalCount: 2, requiredApprovals: 2, readyForWork: true })

      expect(wrapper.get('[data-testid="task-detail-approval-4"]').text()).toContain('Dave (désactivé)')
      expect(wrapper.get('[data-testid="task-detail-approval-5"]').text()).toContain('Eve')
      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toMatch(/^\s*2\s*\/\s*2\s*$/)
      expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(true)
    })

    it('shows no approver and 0 when nobody approved', () => {
      const wrapper = mountDetail({ approvals: [], approvalCount: 0, requiredApprovals: 2 })

      expect(wrapper.findAll('[data-testid^="task-detail-approval-"]').filter((item) => /approval-\d+$/.test(item.attributes('data-testid')!))).toEqual([])
      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toMatch(/^\s*0\s*\/\s*2\s*$/)
    })
  })
})
