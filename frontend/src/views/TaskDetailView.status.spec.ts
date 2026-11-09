import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import {
  CAROL,
  ME,
  installTaskBackend,
  noActions,
  statusRefusalMessages,
  statusTargetsOf,
  taskDetail,
  type FakeTaskBackend,
} from '../testing/fakeTaskBackend'

/**
 * TASK 097: status transitions in the task detail page (/tasks/:id).
 *
 * API used (TASK 040, see tests/Functional/StatusTransitions/StatusTransitionApiTest.php and
 * tests/Functional/TaskDetail/TaskDetailApiTest.php):
 * - GET /api/tasks/{id} -> actions.statusTargets: the statuses the task may move to now
 *   (To do -> In progress ; In progress -> To do, Done ; Done -> In progress, To do only in an
 *   active sprint ; nothing for a blocked task nor for a Done task outside an active sprint);
 * - PUT /api/tasks/{id}/status {"status"} -> 200 the task JSON (no detail-only key: no actions);
 *   moving from todo to in_progress without assignee assigns the current developer;
 *   409 {"error"} blocked / transition not allowed / Done task outside an active sprint.
 *
 * UI contract:
 * - action-status-<target>: one button per entry of actions.statusTargets, and only those; no
 *   status button at all when the list is empty;
 * - a click sends ONE PUT /api/tasks/{id}/status {"status": target};
 * - after the change the page shows the new state (task-detail-status, assignees) AND the
 *   transitions allowed from the new status (refreshed from the API);
 * - a refusal: the API message in a [role="alert"], the detail stays displayed, the status shown
 *   is unchanged.
 */

const LABELS: Record<string, string> = { todo: 'To do', in_progress: 'In progress', done: 'Done' }

function statusButtons(wrapper: VueWrapper): string[] {
  return wrapper
    .findAll('[data-testid^="action-status-"]')
    .map((button) => button.attributes('data-testid')!.replace('action-status-', ''))
    .sort()
}

function assigneeIds(wrapper: VueWrapper): number[] {
  return wrapper
    .findAll('[data-testid^="task-detail-assignee-"]')
    .map((item) => Number(item.attributes('data-testid')!.replace('task-detail-assignee-', '')))
}

function mutations(calls: Array<{ method: string; url: string; body?: unknown }>) {
  return calls.filter((call) => call.method !== 'GET').map((call) => ({ request: `${call.method} ${call.url}`, body: call.body }))
}

/** A detail whose actions.statusTargets follow the API rules for its status / blocked / sprint. */
function detailFor(id: number, status: string, options: { blocked?: boolean; inActiveSprint?: boolean; assignees?: unknown[] } = {}) {
  const { blocked = false, inActiveSprint = true, assignees = [] } = options
  return taskDetail(id, {
    status,
    blocked,
    assignees,
    actions: noActions({ assign: !blocked, statusTargets: statusTargetsOf(status, blocked, inActiveSprint) }),
  })
}

function setup(backend: Partial<FakeTaskBackend>) {
  installAccountBackend()
  return installTaskBackend(backend)
}

async function move(wrapper: VueWrapper, target: string): Promise<void> {
  await wrapper.get(`[data-testid="action-status-${target}"]`).trigger('click')
  await flushPromises()
}

describe('status transitions in the task detail page (TASK 097)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('transitions offered', () => {
    it('offers only In progress for a To do task', async () => {
      setup({ details: { 7: detailFor(7, 'todo') }, activeSprintTaskIds: [7] })

      const { wrapper } = await mountApp('/tasks/7')

      expect(statusButtons(wrapper)).toEqual(['in_progress'])
      expect(wrapper.get('[data-testid="action-status-in_progress"]').text()).toContain('In progress')
    })

    it('offers To do and Done for an In progress task', async () => {
      setup({ details: { 7: detailFor(7, 'in_progress', { assignees: [CAROL] }) }, activeSprintTaskIds: [7] })

      const { wrapper } = await mountApp('/tasks/7')

      expect(statusButtons(wrapper)).toEqual(['done', 'todo'])
    })

    it('offers In progress and To do for a Done task of an active sprint', async () => {
      setup({ details: { 7: detailFor(7, 'done', { assignees: [CAROL] }) }, activeSprintTaskIds: [7] })

      const { wrapper } = await mountApp('/tasks/7')

      expect(statusButtons(wrapper)).toEqual(['in_progress', 'todo'])
    })

    it('offers no transition for a Done task of a closed sprint', async () => {
      setup({ details: { 7: detailFor(7, 'done', { assignees: [CAROL], inActiveSprint: false }) } })

      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('Done')
      expect(statusButtons(wrapper)).toEqual([])
    })

    it.each(['todo', 'in_progress', 'done'])('offers no transition for a blocked %s task', async (status) => {
      setup({ details: { 7: detailFor(7, status, { blocked: true, assignees: [CAROL] }) }, activeSprintTaskIds: [7] })

      const { wrapper } = await mountApp('/tasks/7')

      expect(statusButtons(wrapper)).toEqual([])
    })

    it('only offers what the API allows, never a status the API did not list', async () => {
      // The API is the reference: a To do task whose detail lists no target gets no button.
      setup({ details: { 7: taskDetail(7, { status: 'todo', actions: noActions({ statusTargets: [] }) }) } })

      const { wrapper } = await mountApp('/tasks/7')

      expect(statusButtons(wrapper)).toEqual([])
    })
  })

  describe('changing the status', () => {
    it.each([
      ['todo', 'in_progress'],
      ['in_progress', 'todo'],
      ['in_progress', 'done'],
      ['done', 'in_progress'],
      ['done', 'todo'],
    ])('moves a %s task to %s with one PUT and shows the new status', async (from, to) => {
      const { calls } = setup({ details: { 7: detailFor(7, from, { assignees: [CAROL] }) }, activeSprintTaskIds: [7] })
      const { wrapper } = await mountApp('/tasks/7')

      await move(wrapper, to)

      expect(mutations(calls)).toEqual([{ request: 'PUT /api/tasks/7/status', body: { status: to } }])
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe(LABELS[to])
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('then offers the transitions allowed from the new status', async () => {
      setup({ details: { 7: detailFor(7, 'todo', { assignees: [CAROL] }) }, activeSprintTaskIds: [7] })
      const { wrapper } = await mountApp('/tasks/7')

      await move(wrapper, 'in_progress')
      expect(statusButtons(wrapper)).toEqual(['done', 'todo'])

      await move(wrapper, 'done')
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('Done')
      expect(statusButtons(wrapper)).toEqual(['in_progress', 'todo'])

      await move(wrapper, 'todo')
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('To do')
      expect(statusButtons(wrapper)).toEqual(['in_progress'])
    })

    it('keeps the actions of the detail other than the status targets', async () => {
      const detail = detailFor(7, 'todo', { assignees: [CAROL] })
      detail.actions = { ...(detail.actions as object), approve: true }
      // The creator cannot approve his own task: the current developer (id 1) must not be the creator.
      detail.creator = { id: 2, name: 'Zoe', avatar: null }
      setup({ details: { 7: detail }, activeSprintTaskIds: [7] })
      const { wrapper } = await mountApp('/tasks/7')

      await move(wrapper, 'in_progress')

      expect(wrapper.find('[data-testid="action-approve"]').exists()).toBe(true)
    })
  })

  describe('automatic assignment', () => {
    it('assigns the current developer when a To do task without assignee goes In progress', async () => {
      setup({ details: { 7: detailFor(7, 'todo') }, activeSprintTaskIds: [7] })
      const { wrapper } = await mountApp('/tasks/7')
      expect(assigneeIds(wrapper)).toEqual([])

      await move(wrapper, 'in_progress')

      expect(assigneeIds(wrapper)).toEqual([ME.id])
      expect(wrapper.get(`[data-testid="task-detail-assignee-${ME.id}"]`).text()).toContain('Bob')
    })

    it('keeps the existing assignees when the task already has some', async () => {
      setup({ details: { 7: detailFor(7, 'todo', { assignees: [CAROL] }) }, activeSprintTaskIds: [7] })
      const { wrapper } = await mountApp('/tasks/7')

      await move(wrapper, 'in_progress')

      expect(assigneeIds(wrapper)).toEqual([CAROL.id])
    })
  })

  describe('refusals', () => {
    it.each([
      ['the task was blocked meanwhile', statusRefusalMessages.blocked('Task 7')],
      ['the transition is not allowed', statusRefusalMessages.invalid('Task 7', 'in_progress', 'done')],
      ['the sprint was closed meanwhile', statusRefusalMessages.reopening('Task 7')],
    ])('shows the API message when %s and keeps the status', async (_case, error) => {
      setup({
        details: { 7: detailFor(7, 'in_progress', { assignees: [CAROL] }) },
        activeSprintTaskIds: [7],
        statusRefusals: { 7: { status: 409, error } },
      })
      const { wrapper } = await mountApp('/tasks/7')

      await move(wrapper, 'done')

      expect(wrapper.get('[role="alert"]').text()).toContain(error)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('In progress')
      expect(assigneeIds(wrapper)).toEqual([CAROL.id])
    })

    it('clears the refusal message after a successful change', async () => {
      const { backend } = setup({
        details: { 7: detailFor(7, 'in_progress', { assignees: [CAROL] }) },
        activeSprintTaskIds: [7],
        statusRefusals: { 7: { status: 409, error: statusRefusalMessages.blocked('Task 7') } },
      })
      const { wrapper } = await mountApp('/tasks/7')
      await move(wrapper, 'done')
      expect(wrapper.find('[role="alert"]').exists()).toBe(true)

      delete backend.statusRefusals[7]
      await move(wrapper, 'done')

      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-status"]').text()).toBe('Done')
    })
  })
})
