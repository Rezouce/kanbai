import { describe, expect, it } from 'vitest'
import { mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import TaskDetail from './TaskDetail.vue'
import TaskHistory from './TaskHistory.vue'
import { emptyHistory, taskDetail } from '../../testing/fakeTaskBackend'

/**
 * TASK 151: the avatars of the developers shown in the task detail and in the task history, through
 * DeveloperBadge.vue ([data-testid="developer-badge-avatar"] is the <img>, its src the URL given by
 * the API). A deactivated account is shown like any other (name and avatar, no client filtering).
 */

const ALICE = { id: 1, name: 'Alice', avatar: '/api/developers/1/avatar?v=1' }
const BOB = { id: 2, name: 'Bob', avatar: '/api/developers/2/avatar?v=4' }
const DAVE_DEACTIVATED = { id: 4, name: 'Dave (désactivé)', avatar: '/api/developers/4/avatar?v=2' }

const avatarIn = (scope: Pick<DOMWrapper<Element>, 'get' | 'findAll'>): string | undefined =>
  scope.get('[data-testid="developer-badge-avatar"]').attributes('src')

const avatarsIn = (scope: Pick<DOMWrapper<Element>, 'get' | 'findAll'>): (string | undefined)[] =>
  scope.findAll('[data-testid="developer-badge-avatar"]').map((img) => img.attributes('src'))

function mountDetail(overrides: Record<string, unknown>): VueWrapper {
  return mount(TaskDetail, {
    props: { detail: taskDetail(7, overrides) as never, history: emptyHistory(7) as never, currentDeveloperId: 99 },
  })
}

const blockage = (id: number, blockedBy: unknown, unblockedBy: unknown = null) => ({
  id,
  comment: `Blockage ${id}`,
  blockedAt: '2026-10-14T08:00:00.000+00:00',
  blockedBy,
  unblockedAt: unblockedBy === null ? null : '2026-10-15T08:00:00.000+00:00',
  unblockedBy,
})

const history = (overrides: Record<string, unknown>) => ({ ...emptyHistory(7), ...overrides })

describe('Avatars in the task detail and history (TASK 151)', () => {
  it('shows the avatar of the author of a comment', () => {
    const wrapper = mountDetail({
      comments: [
        {
          id: 11,
          author: BOB,
          content: null,
          attachments: [],
          sprintOccurrence: null,
          createdAt: '2026-10-14T08:00:00.000+00:00',
          updatedAt: '2026-10-14T08:00:00.000+00:00',
        },
      ],
    })

    const comment = wrapper.get('[data-testid="task-detail-comment-11"]')
    expect(avatarIn(comment)).toBe(BOB.avatar)
    expect(comment.text()).toContain('Bob')
  })

  it('shows the avatar of each approver, deactivated accounts included', () => {
    const wrapper = mountDetail({ approvals: [BOB, DAVE_DEACTIVATED], approvalCount: 2 })

    expect(avatarIn(wrapper.get('[data-testid="task-detail-approval-2"]'))).toBe(BOB.avatar)
    const dave = wrapper.get('[data-testid="task-detail-approval-4"]')
    expect(avatarIn(dave)).toBe(DAVE_DEACTIVATED.avatar)
    expect(dave.text()).toContain('Dave (désactivé)')
  })

  it('shows the avatars of who blocked and who unblocked in the detail', () => {
    const wrapper = mountDetail({ blockages: [blockage(21, ALICE, DAVE_DEACTIVATED)] })

    expect(avatarsIn(wrapper.get('[data-testid="task-detail-blockage-21"]'))).toEqual([ALICE.avatar, DAVE_DEACTIVATED.avatar])
  })

  it('shows the avatars of who blocked and who unblocked in the history', () => {
    const wrapper = mount(TaskHistory, { props: { history: history({ blockages: [blockage(21, ALICE, BOB), blockage(22, DAVE_DEACTIVATED)] }) as never } })

    expect(avatarsIn(wrapper.get('[data-testid="task-history-blockage-21"]'))).toEqual([ALICE.avatar, BOB.avatar])
    const dave = wrapper.get('[data-testid="task-history-blockage-22"]')
    expect(avatarsIn(dave)).toEqual([DAVE_DEACTIVATED.avatar])
    expect(dave.text()).toContain('Dave (désactivé)')
  })

  it('shows the avatar of who archived the task', () => {
    const archive = { archivedAt: '2026-10-20T08:00:00.000+00:00', archivedBy: DAVE_DEACTIVATED, comment: 'Obsolète' }
    const wrapper = mount(TaskHistory, { props: { history: history({ archive }) as never } })

    const archived = wrapper.get('[data-testid="task-history-archived"]')
    expect(avatarIn(archived)).toBe(DAVE_DEACTIVATED.avatar)
    expect(archived.text()).toContain('Dave (désactivé)')
  })

  it('shows the new image once the avatar is replaced (new versioned URL from the API)', async () => {
    const wrapper = mount(TaskHistory, { props: { history: history({ blockages: [blockage(21, ALICE)] }) as never } })

    const replaced = { ...ALICE, avatar: '/api/developers/1/avatar?v=2' }
    await wrapper.setProps({ history: history({ blockages: [blockage(21, replaced)] }) as never })

    expect(avatarIn(wrapper.get('[data-testid="task-history-blockage-21"]'))).toBe('/api/developers/1/avatar?v=2')
  })
})
