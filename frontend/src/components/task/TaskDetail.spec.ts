import { describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import TaskDetail from './TaskDetail.vue'

/**
 * TASK 070: TaskDetail.vue, the detail panel of a task.
 *
 * Props:
 * - detail: the body of GET /api/tasks/{id} (type TaskDetail of api/tasks.ts): the task JSON plus
 *   approvals (developer summaries), comments (comment JSON, oldest first), attachments (direct
 *   attachments, with their download url), blockages (blockage JSON) and actions.
 * - history: the body of GET /api/tasks/{id}/history (type TaskHistory), shown by the existing
 *   TaskHistory component (TASK 056, root [data-testid="task-history"]).
 *
 * data-testid contract (every element is rendered once per item of its list):
 * - task-detail: root.
 * - task-detail-title: the title.
 * - task-detail-description: the rich description (its text is shown, the TipTap document read).
 * - task-detail-dod: the rich DoD (same).
 * - task-detail-project / task-detail-team / task-detail-type: the names.
 * - task-detail-story-points: the story points ("-" when null).
 * - task-detail-assignees: container; task-detail-assignee-<id> per assignee (name).
 * - task-detail-approval-count: "<approvalCount> / <requiredApprovals>" (text contains both numbers).
 * - task-detail-approvals: container; task-detail-approval-<id> per approval (name).
 * - task-detail-ready: the "Ready for work" tag, only when readyForWork.
 * - task-detail-blocked: the "Blocked" tag, only when blocked.
 * - task-detail-blockages: container; task-detail-blockage-<id> per blockage (its comment),
 *   task-detail-blockage-unblocked-<id> only once unblocked.
 * - task-detail-comments: container; task-detail-comment-<id> per comment (author name and plain
 *   text of the content), task-detail-comment-attachment-<id> per attachment of the comment.
 * - task-detail-attachments: container; task-detail-attachment-<id> per direct attachment: a link
 *   whose href is the attachment url (download) and whose text is the original name.
 * - Actions (buttons; an action is "available" when its button exists AND is not disabled):
 *   action-edit (actions.edit), action-status-todo / action-status-in_progress / action-status-done
 *   (actions.statusTargets), action-assign (actions.assign), action-approve (actions.approve),
 *   action-withdraw-approval (actions.withdrawApproval), action-block (actions.block),
 *   action-unblock (actions.unblock), action-change-team (actions.changeTeam),
 *   action-delete (actions.delete).
 * - Direct attachment controls (TASK 152, actions.attachments): attachment-add-file / attachment-add
 *   (add), attachment-replace-file-<id> / attachment-replace-<id> (replace), attachment-delete-<id>
 *   (delete). They exist only when actions.attachments.
 * - TASK 152: the detail recomputes no rule; every action follows `actions` only (a blocked task
 *   included).
 *   An unavailable action is either absent or disabled: the tests accept both.
 */

const doc = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

const alice = { id: 1, name: 'Alice', avatar: null }
const bob = { id: 2, name: 'Bob', avatar: null }

const actions = (overrides: Record<string, unknown> = {}) => ({
  edit: true,
  statusTargets: ['in_progress'],
  assign: true,
  approve: false,
  withdrawApproval: false,
  block: false,
  unblock: false,
  changeTeam: true,
  delete: 'delete',
  attachments: true,
  ...overrides,
})

const detail = (overrides: Record<string, unknown> = {}) => ({
  id: 7,
  title: 'Detail task',
  description: doc('Rich description'),
  dod: doc('Rich DoD'),
  project: { id: 3, name: 'Kanbai project' },
  team: { id: 4, name: 'Core team' },
  type: { id: 5, name: 'Feature' },
  storyPoints: 5,
  status: 'todo',
  backlogPosition: 0,
  blocked: false,
  readyForWork: false,
  approvalCount: 1,
  requiredApprovals: 2,
  creator: alice,
  assignees: [bob],
  createdAt: '2026-10-01T08:00:00.000+00:00',
  updatedAt: '2026-10-02T08:00:00.000+00:00',
  approvals: [bob],
  comments: [],
  attachments: [],
  blockages: [],
  actions: actions(),
  ...overrides,
})

const history = () => ({
  task: { id: 7, title: 'Detail task' },
  archive: null,
  sprints: [],
  blockages: [],
})

function mountDetail(detailOverrides: Record<string, unknown> = {}) {
  return mount(TaskDetail, {
    props: { detail: detail(detailOverrides) as never, history: history() as never },
  })
}

/** An action is available when its button exists and is not disabled. */
function isAvailable(wrapper: VueWrapper, testid: string): boolean {
  const button = wrapper.find(`[data-testid="${testid}"]`)
  return button.exists() && !(button.element as HTMLButtonElement).disabled
}

describe('TaskDetail: content', () => {
  it('shows the title, the rich description and the rich DoD', () => {
    const wrapper = mountDetail()

    expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="task-detail-title"]').text()).toContain('Detail task')
    expect(wrapper.get('[data-testid="task-detail-description"]').text()).toContain('Rich description')
    expect(wrapper.get('[data-testid="task-detail-dod"]').text()).toContain('Rich DoD')
  })

  it('shows the project, the team and the type', () => {
    const wrapper = mountDetail()

    expect(wrapper.get('[data-testid="task-detail-project"]').text()).toContain('Kanbai project')
    expect(wrapper.get('[data-testid="task-detail-team"]').text()).toContain('Core team')
    expect(wrapper.get('[data-testid="task-detail-type"]').text()).toContain('Feature')
  })

  it('shows the story points, or "-" when there are none', () => {
    expect(mountDetail().get('[data-testid="task-detail-story-points"]').text()).toContain('5')
    expect(mountDetail({ storyPoints: null }).get('[data-testid="task-detail-story-points"]').text()).toContain('-')
  })

  it('shows the assignees', () => {
    const wrapper = mountDetail({ assignees: [bob, alice] })

    expect(wrapper.get('[data-testid="task-detail-assignee-2"]').text()).toContain('Bob')
    expect(wrapper.get('[data-testid="task-detail-assignee-1"]').text()).toContain('Alice')
  })

  it('shows the approvals and their count', () => {
    const wrapper = mountDetail({ approvalCount: 1, requiredApprovals: 2, approvals: [bob] })

    expect(wrapper.get('[data-testid="task-detail-approval-2"]').text()).toContain('Bob')
    const count = wrapper.get('[data-testid="task-detail-approval-count"]').text()
    expect(count).toContain('1')
    expect(count).toContain('2')
  })
})

describe('TaskDetail: tags', () => {
  it('shows the Ready for work tag only when the task is ready', () => {
    expect(mountDetail({ readyForWork: true }).find('[data-testid="task-detail-ready"]').exists()).toBe(true)
    expect(mountDetail({ readyForWork: false }).find('[data-testid="task-detail-ready"]').exists()).toBe(false)
  })

  it('shows the Blocked tag only when the task is blocked', () => {
    expect(mountDetail({ blocked: true }).find('[data-testid="task-detail-blocked"]').exists()).toBe(true)
    expect(mountDetail({ blocked: false }).find('[data-testid="task-detail-blocked"]').exists()).toBe(false)
  })

  it('shows the blockage history, with the unblocking of the closed blockages', () => {
    const wrapper = mountDetail({
      blocked: true,
      blockages: [
        {
          id: 11,
          comment: 'First blockage',
          blockedAt: '2026-10-03T08:00:00.000+00:00',
          blockedBy: alice,
          unblockedAt: '2026-10-04T08:00:00.000+00:00',
          unblockedBy: bob,
        },
        {
          id: 12,
          comment: 'Second blockage',
          blockedAt: '2026-10-05T08:00:00.000+00:00',
          blockedBy: alice,
          unblockedAt: null,
          unblockedBy: null,
        },
      ],
    })

    expect(wrapper.get('[data-testid="task-detail-blockage-11"]').text()).toContain('First blockage')
    expect(wrapper.get('[data-testid="task-detail-blockage-12"]').text()).toContain('Second blockage')
    expect(wrapper.find('[data-testid="task-detail-blockage-unblocked-11"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-detail-blockage-unblocked-12"]').exists()).toBe(false)
  })
})

describe('TaskDetail: comments and attachments', () => {
  it('shows the comments in the given order, with author and plain text', () => {
    const wrapper = mountDetail({
      comments: [
        { id: 21, author: alice, content: doc('First comment'), attachments: [], sprintOccurrence: null, createdAt: '2026-10-01T09:00:00.000+00:00', updatedAt: '2026-10-01T09:00:00.000+00:00' },
        { id: 22, author: bob, content: doc('Second comment'), attachments: [], sprintOccurrence: null, createdAt: '2026-10-01T10:00:00.000+00:00', updatedAt: '2026-10-01T10:00:00.000+00:00' },
      ],
    })

    const rows = wrapper.findAll('[data-testid^="task-detail-comment-"]').filter((row) => /^task-detail-comment-\d+$/.test(row.attributes('data-testid') ?? ''))
    expect(rows.map((row) => row.attributes('data-testid'))).toEqual(['task-detail-comment-21', 'task-detail-comment-22'])
    expect(rows[0].text()).toContain('Alice')
    expect(rows[0].text()).toContain('First comment')
    expect(rows[1].text()).toContain('Bob')
    expect(rows[1].text()).toContain('Second comment')
  })

  it('shows the attachments of a comment', () => {
    const wrapper = mountDetail({
      comments: [
        {
          id: 21,
          author: alice,
          content: doc('With a file'),
          attachments: [
            { id: 31, originalName: 'logs.txt', mimeType: 'text/plain', size: 9, context: 'comment', uploadedBy: alice, createdAt: '2026-10-01T09:00:00.000+00:00', url: '/api/attachments/31' },
          ],
          sprintOccurrence: null,
          createdAt: '2026-10-01T09:00:00.000+00:00',
          updatedAt: '2026-10-01T09:00:00.000+00:00',
        },
      ],
    })

    expect(wrapper.get('[data-testid="task-detail-comment-attachment-31"]').text()).toContain('logs.txt')
  })

  it('makes the direct attachments of the task downloadable', () => {
    const wrapper = mountDetail({
      attachments: [
        { id: 41, originalName: 'notes.txt', mimeType: 'text/plain', size: 12, context: 'task', uploadedBy: bob, createdAt: '2026-10-01T09:00:00.000+00:00', url: '/api/attachments/41' },
      ],
    })

    const link = wrapper.get('[data-testid="task-detail-attachment-41"]')
    expect(link.text()).toContain('notes.txt')
    const anchor = link.element.tagName === 'A' ? link : link.find('a')
    expect(anchor.attributes('href')).toBe('/api/attachments/41')
  })
})

describe('TaskDetail: sprint history', () => {
  it('shows the sprint history of the task (TaskHistory component)', () => {
    const wrapper = mount(TaskDetail, {
      props: {
        detail: detail() as never,
        history: {
          task: { id: 7, title: 'Detail task' },
          archive: null,
          sprints: [
            {
              sprint: { id: 5, number: 1, name: 'Sprint 1 - Core', team: { id: 4, name: 'Core team', archived: false }, startedAt: '2026-10-01T08:00:00.000+00:00', endedAt: '2026-10-14T08:00:00.000+00:00' },
              occurrence: { id: 50, addedAfterStart: false, addedAt: '2026-10-01T08:00:00.000+00:00', statusAtStart: 'todo', statusAtEnd: 'done', plannedStoryPoints: 5, initialTotalStoryPoints: 5, expectedStatus: 'done', typeAtEntry: { id: 5, name: 'Feature' }, doneStoryPoints: 5, revisedRemainingStoryPoints: 0, revisedTotalStoryPoints: 5 },
              closingComment: null,
              blockages: [],
            },
          ],
          blockages: [],
        } as never,
      },
    })

    expect(wrapper.find('[data-testid="task-history"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="task-history-sprint-5"]').text()).toContain('Sprint 1 - Core')
  })
})

describe('TaskDetail: actions', () => {
  it('makes no action available on a task locked in an active sprint', () => {
    const wrapper = mountDetail({
      status: 'in_progress',
      actions: actions({ edit: false, statusTargets: [], assign: false, block: false, changeTeam: false, delete: false }),
    })

    for (const testid of ['action-edit', 'action-status-todo', 'action-status-in_progress', 'action-status-done', 'action-assign', 'action-block', 'action-change-team', 'action-delete']) {
      expect(isAvailable(wrapper, testid), `${testid} should be unavailable`).toBe(false)
    }
  })

  it('makes the actions of a backlog task available according to the data', () => {
    const wrapper = mountDetail({
      actions: actions({ edit: true, statusTargets: ['in_progress'], assign: true, block: false, changeTeam: true, delete: 'delete' }),
    })

    expect(isAvailable(wrapper, 'action-edit')).toBe(true)
    expect(isAvailable(wrapper, 'action-status-in_progress')).toBe(true)
    expect(isAvailable(wrapper, 'action-status-todo')).toBe(false)
    expect(isAvailable(wrapper, 'action-status-done')).toBe(false)
    expect(isAvailable(wrapper, 'action-assign')).toBe(true)
    expect(isAvailable(wrapper, 'action-block')).toBe(false)
    expect(isAvailable(wrapper, 'action-change-team')).toBe(true)
    expect(isAvailable(wrapper, 'action-delete')).toBe(true)
  })

  it('offers the reopening of a Done task of an active sprint, but not its blocking or deletion', () => {
    const wrapper = mountDetail({
      status: 'done',
      actions: actions({ edit: false, statusTargets: ['in_progress', 'todo'], block: false, changeTeam: false, delete: false }),
    })

    expect(isAvailable(wrapper, 'action-status-in_progress')).toBe(true)
    expect(isAvailable(wrapper, 'action-status-todo')).toBe(true)
    expect(isAvailable(wrapper, 'action-status-done')).toBe(false)
    expect(isAvailable(wrapper, 'action-block')).toBe(false)
    expect(isAvailable(wrapper, 'action-delete')).toBe(false)
  })

  it('offers only the unblocking of a blocked task', () => {
    const wrapper = mountDetail({
      status: 'in_progress',
      blocked: true,
      actions: actions({ edit: false, statusTargets: [], assign: false, block: false, unblock: true, changeTeam: false, delete: false }),
    })

    expect(isAvailable(wrapper, 'action-unblock')).toBe(true)
    expect(isAvailable(wrapper, 'action-block')).toBe(false)
    expect(isAvailable(wrapper, 'action-assign')).toBe(false)
    expect(isAvailable(wrapper, 'action-status-todo')).toBe(false)
    expect(isAvailable(wrapper, 'action-status-done')).toBe(false)
  })

  it('offers the approval and the withdrawal of an approval according to the data', () => {
    const approvable = mountDetail({ actions: actions({ approve: true, withdrawApproval: false }) })
    expect(isAvailable(approvable, 'action-approve')).toBe(true)
    expect(isAvailable(approvable, 'action-withdraw-approval')).toBe(false)

    const withdrawable = mountDetail({ actions: actions({ approve: false, withdrawApproval: true }) })
    expect(isAvailable(withdrawable, 'action-approve')).toBe(false)
    expect(isAvailable(withdrawable, 'action-withdraw-approval')).toBe(true)
  })

  it('makes no action available on an archived task that cannot be approved or deleted', () => {
    const wrapper = mountDetail({
      actions: actions({ approve: false, withdrawApproval: false, block: false, delete: false }),
    })

    expect(isAvailable(wrapper, 'action-approve')).toBe(false)
    expect(isAvailable(wrapper, 'action-withdraw-approval')).toBe(false)
    expect(isAvailable(wrapper, 'action-block')).toBe(false)
    expect(isAvailable(wrapper, 'action-delete')).toBe(false)
  })
})

describe('TaskDetail: actions are the only source of truth (TASK 152)', () => {
  const attachment = { id: 41, originalName: 'notes.txt', mimeType: 'text/plain', size: 12, context: 'task', uploadedBy: bob, createdAt: '2026-10-01T09:00:00.000+00:00', url: '/api/attachments/41' }
  const attachmentControls = ['attachment-add-file', 'attachment-add', 'attachment-replace-file-41', 'attachment-replace-41', 'attachment-delete-41']

  it('shows Edit on a blocked task when actions.edit is true', () => {
    const wrapper = mountDetail({ blocked: true, actions: actions({ edit: true, statusTargets: [], assign: false, unblock: true }) })

    expect(isAvailable(wrapper, 'action-edit')).toBe(true)
  })

  it('hides Edit when actions.edit is false', () => {
    const wrapper = mountDetail({ actions: actions({ edit: false }) })

    expect(isAvailable(wrapper, 'action-edit')).toBe(false)
  })

  it('shows the attachment controls when actions.attachments is true, even when the task cannot be edited', () => {
    const wrapper = mountDetail({ attachments: [attachment], actions: actions({ edit: false, attachments: true }) })

    for (const testid of attachmentControls) {
      expect(wrapper.find(`[data-testid="${testid}"]`).exists(), `${testid} should be shown`).toBe(true)
    }
  })

  it('hides the attachment controls when actions.attachments is false, even when the task can be edited', () => {
    const wrapper = mountDetail({ attachments: [attachment], actions: actions({ edit: true, attachments: false }) })

    for (const testid of attachmentControls) {
      expect(wrapper.find(`[data-testid="${testid}"]`).exists(), `${testid} should be hidden`).toBe(false)
    }
    expect(wrapper.get('[data-testid="task-detail-attachment-41"]').text()).toContain('notes.txt')
  })

  it('follows the given actions on a blocked task without recomputing them', () => {
    const wrapper = mountDetail({
      blocked: true,
      assignees: [],
      actions: actions({ statusTargets: ['in_progress'], assign: true, block: true, unblock: true }),
    })

    expect(isAvailable(wrapper, 'action-status-in_progress')).toBe(true)
    expect(isAvailable(wrapper, 'action-assign')).toBe(true)
    expect(isAvailable(wrapper, 'action-block')).toBe(true)
    expect(isAvailable(wrapper, 'action-unblock')).toBe(true)
  })
})
