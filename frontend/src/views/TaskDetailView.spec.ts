import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { createAppRouter } from '../router'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 106: the task detail is reachable in the SPA through a shareable URL.
 *
 * Contract used by these tests:
 * - Route `/tasks/:id`, named `task-detail` (src/router.ts), with its own view component (not a
 *   section view): the backlog, the Kanban and the closed sprints open a task with
 *   `{ name: 'task-detail', params: { id } }` (or the path /tasks/<id>), so the link can be shared
 *   and reloaded. It needs a session like the sections (anonymous: the login form, no detail).
 * - The view loads GET /api/tasks/{id} (fetchTaskDetail) and GET /api/tasks/{id}/history
 *   (fetchTaskHistory), then shows the existing TaskDetail component (data-testid contract of
 *   components/task/TaskDetail.spec.ts: task-detail, task-detail-title, task-detail-description,
 *   task-detail-dod, task-detail-project/-team/-type/-story-points, task-detail-assignee-<id>,
 *   task-detail-approval-<id>, task-detail-ready, task-detail-blocked, task-detail-blockage-<id>,
 *   task-detail-comment-<id>, task-detail-attachment-<id>, action-*; the sprint history is the
 *   TaskHistory component, [data-testid="task-history"]).
 * - Changing the id in the URL (/tasks/7 -> /tasks/8) loads and shows the other task.
 * - Unknown task (404) or failed load: the API message in a [role="alert"], no task-detail.
 * - Description and DoD are rendered rich and read only (RichTextView, TASK 086): images and files
 *   point to /api/attachments/{attachmentId}.
 * - Only the actions given by the API are offered: an unavailable action is absent or disabled.
 */

type Doc = Record<string, unknown>
const text = (value: string, marks?: Doc[]): Doc => (marks ? { type: 'text', text: value, marks } : { type: 'text', text: value })
const paragraph = (...content: Doc[]): Doc => ({ type: 'paragraph', content })
const doc = (...content: Doc[]): Doc => ({ type: 'doc', content })

const ACTION_IDS = [
  'action-edit',
  'action-status-todo',
  'action-status-in_progress',
  'action-status-done',
  'action-assign',
  'action-approve',
  'action-withdraw-approval',
  'action-block',
  'action-unblock',
  'action-change-team',
  'action-delete',
]

function available(wrapper: VueWrapper, testId: string): boolean {
  const button = wrapper.find(`[data-testid="${testId}"]`)
  return button.exists() && button.attributes('disabled') === undefined
}

function availableActions(wrapper: VueWrapper): string[] {
  return ACTION_IDS.filter((id) => available(wrapper, id))
}

function taskCalls(calls: Array<{ method: string; url: string }>, path: string) {
  return calls.filter((call) => call.method === 'GET' && call.url.split('?')[0] === path)
}

describe('task detail page (TASK 106)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('route', () => {
    it('gives the detail of a task a shareable URL /tasks/<id>', () => {
      const router = createAppRouter()

      expect(router.resolve({ name: 'task-detail', params: { id: 42 } }).path).toBe('/tasks/42')

      const resolved = router.resolve('/tasks/42')
      expect(resolved.name).toBe('task-detail')
      expect(resolved.params.id).toBe('42')
    })

    it('has its own view, distinct from the backlog, Kanban and closed sprints views', () => {
      const router = createAppRouter()
      const viewOf = (path: string) => {
        const matched = router.resolve(path).matched
        return matched[matched.length - 1]?.components?.default
      }

      const detailView = viewOf('/tasks/42')
      expect(detailView).toBeDefined()
      for (const path of ['/backlog', '/kanban', '/sprints/closed']) {
        expect(viewOf(path), path).not.toBe(detailView)
      }
    })
  })

  describe('opening the URL', () => {
    it('loads the task and its history and shows the detail (page load of a shared link)', async () => {
      installAccountBackend()
      const { calls } = installTaskBackend({ details: { 7: taskDetail(7, { title: 'Shared task' }) } })

      const { wrapper } = await mountApp('/tasks/7')

      expect(taskCalls(calls, '/api/tasks/7')).toHaveLength(1)
      expect(taskCalls(calls, '/api/tasks/7/history')).toHaveLength(1)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Shared task')
      expect(wrapper.find('[data-testid="task-history"]').exists()).toBe(true)
    })

    it.each([
      ['/backlog', 'view-backlog'],
      ['/kanban', 'view-kanban'],
      ['/sprints/closed', 'view-closed-sprints'],
    ])('opens from %s and goes back to it', async (sectionPath, sectionView) => {
      installAccountBackend()
      installTaskBackend({ details: { 7: taskDetail(7, { title: 'Opened task' }) } })
      const { wrapper, router } = await mountApp(sectionPath)
      expect(wrapper.find(`[data-testid="${sectionView}"]`).exists()).toBe(true)

      await router.push({ name: 'task-detail', params: { id: 7 } })
      await flushPromises()

      expect(router.currentRoute.value.path).toBe('/tasks/7')
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Opened task')

      router.back()
      await vi.waitFor(() => expect(router.currentRoute.value.path).toBe(sectionPath))
      await flushPromises()
      expect(wrapper.find(`[data-testid="${sectionView}"]`).exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(false)
    })

    it('shows the other task when the id of the URL changes', async () => {
      installAccountBackend()
      const { calls } = installTaskBackend({
        details: { 7: taskDetail(7, { title: 'First task' }), 8: taskDetail(8, { title: 'Second task' }) },
      })
      const { wrapper, router } = await mountApp('/tasks/7')
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('First task')

      await router.push('/tasks/8')
      await flushPromises()

      expect(taskCalls(calls, '/api/tasks/8')).toHaveLength(1)
      expect(taskCalls(calls, '/api/tasks/8/history')).toHaveLength(1)
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Second task')
    })

    it('shows the API message for an unknown task, and no detail', async () => {
      installAccountBackend()
      installTaskBackend({ details: {} })

      const { wrapper } = await mountApp('/tasks/404')

      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(false)
      const alert = wrapper.find('[role="alert"]')
      expect(alert.exists()).toBe(true)
      expect(alert.text()).toContain('Task not found.')
    })

    it('shows nothing of the task without a session', async () => {
      installAccountBackend({ authenticated: false })
      const { calls } = installTaskBackend({ details: { 7: taskDetail(7, { title: 'Secret task' }) } })

      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain('Secret task')
      expect(taskCalls(calls, '/api/tasks/7')).toHaveLength(0)
    })
  })

  describe('content', () => {
    it('shows every field of the task', async () => {
      installAccountBackend()
      installTaskBackend({
        details: {
          7: taskDetail(7, {
            title: 'Complete task',
            project: { id: 30, name: 'Kanbai project' },
            team: { id: 1, name: 'Équipe Alpha' },
            type: { id: 50, name: 'Bug' },
            storyPoints: 8,
            assignees: [CAROL],
            approvals: [{ id: 4, name: 'Dave', avatar: null }],
            approvalCount: 1,
            requiredApprovals: 2,
            comments: [
              {
                id: 90,
                author: CAROL,
                content: doc(paragraph(text('A comment'))),
                attachments: [],
                sprintOccurrence: null,
                createdAt: '2026-10-03T08:00:00.000+00:00',
                updatedAt: '2026-10-03T08:00:00.000+00:00',
              },
            ],
            attachments: [
              {
                id: 60,
                originalName: 'spec.pdf',
                mimeType: 'application/pdf',
                size: 10,
                url: '/api/attachments/60',
                createdAt: '2026-10-03T08:00:00.000+00:00',
              },
            ],
            blockages: [
              {
                id: 70,
                comment: 'Waiting for the API',
                blockedAt: '2026-10-04T08:00:00.000+00:00',
                blockedBy: CAROL,
                unblockedAt: '2026-10-05T08:00:00.000+00:00',
                unblockedBy: CAROL,
              },
            ],
          }),
        },
      })

      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Complete task')
      expect(wrapper.get('[data-testid="task-detail-project"]').text()).toContain('Kanbai project')
      expect(wrapper.get('[data-testid="task-detail-team"]').text()).toContain('Équipe Alpha')
      expect(wrapper.get('[data-testid="task-detail-type"]').text()).toContain('Bug')
      expect(wrapper.get('[data-testid="task-detail-story-points"]').text()).toContain('8')
      expect(wrapper.get('[data-testid="task-detail-description"]').text()).toContain('Description of task 7')
      expect(wrapper.get('[data-testid="task-detail-dod"]').text()).toContain('DoD of task 7')
      expect(wrapper.get('[data-testid="task-detail-assignee-3"]').text()).toContain('Carol')
      expect(wrapper.get('[data-testid="task-detail-approval-4"]').text()).toContain('Dave')
      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toMatch(/1.*2/)
      expect(wrapper.get('[data-testid="task-detail-comment-90"]').text()).toContain('A comment')
      expect(wrapper.get('[data-testid="task-detail-attachment-60"]').attributes('href')).toBe('/api/attachments/60')
      expect(wrapper.get('[data-testid="task-detail-blockage-70"]').text()).toContain('Waiting for the API')
      expect(wrapper.find('[data-testid="task-history"]').exists()).toBe(true)
    })

    it('renders the description and the DoD with their formatting and their images, read only', async () => {
      installAccountBackend()
      installTaskBackend({
        details: {
          7: taskDetail(7, {
            description: doc(
              paragraph(text('Users '), text('cannot', [{ type: 'bold' }]), text(' log in')),
              { type: 'image', attrs: { attachmentId: 12, alt: 'Login error', title: null } },
            ),
            dod: doc(
              { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph(text('Login works', [{ type: 'italic' }]))] }] },
              { type: 'image', attrs: { attachmentId: 13, alt: null, title: null } },
            ),
          }),
        },
      })

      const { wrapper } = await mountApp('/tasks/7')

      const description = wrapper.get('[data-testid="task-detail-description"]')
      expect(description.get('strong').text()).toBe('cannot')
      expect(description.get('img').attributes('src')).toBe('/api/attachments/12')
      expect(description.text()).not.toContain('{')

      const dod = wrapper.get('[data-testid="task-detail-dod"]')
      expect(dod.get('li em').text()).toBe('Login works')
      expect(dod.get('img').attributes('src')).toBe('/api/attachments/13')

      // The task itself is read only; the comment form (TASK 088, [data-testid="task-comments"]) is
      // not a field of the task and may hold its own editor.
      const taskEditors = wrapper
        .findAll('[data-testid="task-detail"] [contenteditable="true"]')
        .filter((editor) => editor.element.closest('[data-testid="task-comments"]') === null)
      expect(taskEditors.length).toBe(0)
    })

    it('shows the Ready for work and Blocked tags only when they apply', async () => {
      installAccountBackend()
      installTaskBackend({
        details: {
          7: taskDetail(7, { readyForWork: true, blocked: false }),
          8: taskDetail(8, { readyForWork: false, blocked: true }),
        },
      })

      const { wrapper, router } = await mountApp('/tasks/7')
      expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(false)

      await router.push('/tasks/8')
      await flushPromises()
      expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-blocked"]').exists()).toBe(true)
    })
  })

  describe('actions', () => {
    it('offers only the actions given by the API for a backlog task', async () => {
      installAccountBackend()
      installTaskBackend({
        details: {
          7: taskDetail(7, {
            creator: CAROL,
            actions: noActions({ edit: true, statusTargets: ['in_progress'], assign: true, approve: true, changeTeam: true, delete: 'delete' }),
          }),
        },
      })

      const { wrapper } = await mountApp('/tasks/7')

      expect(availableActions(wrapper).sort()).toEqual(
        ['action-approve', 'action-assign', 'action-change-team', 'action-delete', 'action-edit', 'action-status-in_progress'].sort(),
      )
    })

    it('offers only the unblocking of a blocked task of the active sprint', async () => {
      installAccountBackend()
      installTaskBackend({
        details: { 7: taskDetail(7, { blocked: true, status: 'in_progress', actions: noActions({ unblock: true }) }) },
      })

      const { wrapper } = await mountApp('/tasks/7')

      expect(availableActions(wrapper)).toEqual(['action-unblock'])
    })

    it('offers the status changes and the blocking of a task of the active sprint, but not its edition', async () => {
      installAccountBackend()
      installTaskBackend({
        details: {
          7: taskDetail(7, { status: 'in_progress', actions: noActions({ statusTargets: ['todo', 'done'], assign: true, block: true }) }),
        },
      })

      const { wrapper } = await mountApp('/tasks/7')

      expect(availableActions(wrapper).sort()).toEqual(
        ['action-assign', 'action-block', 'action-status-done', 'action-status-todo'].sort(),
      )
    })

    it('offers no action on an archived task', async () => {
      installAccountBackend()
      installTaskBackend({ details: { 7: taskDetail(7, { actions: noActions() }) } })

      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(availableActions(wrapper)).toEqual([])
    })
  })
})
