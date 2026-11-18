import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, installTaskBackend, noActions, taskDetail, type FakeTaskBackend } from '../testing/fakeTaskBackend'

/**
 * TASK 199: the refusals of the actions of the task detail page (/tasks/:id) carrying a known
 * `code` are shown in French (apiErrorLabel of frenchDisplay.ts, with the task title), in a
 * [role="alert"], never with the English server message; an unknown code keeps the server message.
 * Scenario: the task was archived by someone else while the page was open.
 */

const ARCHIVED = 'Task "Fix login" is archived: it is read only.'
const FRENCH = 'La tâche « Fix login » est archivée : elle est en lecture seule.'
const archived = { status: 409, error: ARCHIVED, code: 'task_archived' }

async function openTask(backend: Partial<FakeTaskBackend>, actions: Record<string, unknown>): Promise<VueWrapper> {
  installAccountBackend()
  installTaskBackend({
    details: {
      7: taskDetail(7, { title: 'Fix login', status: 'todo', assignees: [CAROL], creator: CAROL, actions: noActions(actions) }),
    },
    ...backend,
  })
  const { wrapper } = await mountApp('/tasks/7')
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return wrapper
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

function alerts(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[role="alert"]').map((alert) => alert.text())
}

describe('translated refusals in the task detail page (TASK 199)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('shows a task_archived refusal of « M\'assigner » in French', async () => {
    const wrapper = await openTask({ assignmentRefusals: { 7: archived } }, { assign: true })

    await click(wrapper, 'action-assign')

    expect(alerts(wrapper)).toContain(FRENCH)
    expect(wrapper.text()).not.toContain(ARCHIVED)
  })

  it('shows a task_archived refusal of the removal of an assignee in French', async () => {
    const wrapper = await openTask({ assignmentRefusals: { 7: archived } }, { assign: true })

    await click(wrapper, `task-detail-unassign-${CAROL.id}`)

    expect(alerts(wrapper)).toContain(FRENCH)
    expect(wrapper.text()).not.toContain(ARCHIVED)
  })

  it('shows a task_archived refusal of a status change in French', async () => {
    const wrapper = await openTask({ statusRefusals: { 7: archived } }, { statusTargets: ['in_progress'] })

    await click(wrapper, 'action-status-in_progress')

    expect(alerts(wrapper)).toContain(FRENCH)
    expect(wrapper.text()).not.toContain(ARCHIVED)
  })

  it('shows a task_archived refusal of the approval in French', async () => {
    const wrapper = await openTask({ approvalRefusals: { 7: archived } }, { approve: true })

    await click(wrapper, 'action-approve')

    expect(alerts(wrapper)).toContain(FRENCH)
    expect(wrapper.text()).not.toContain(ARCHIVED)
  })

  it('keeps the server message for an unknown code', async () => {
    const wrapper = await openTask(
      { assignmentRefusals: { 7: { status: 409, error: 'Something new happened.', code: 'some_future_code' } } },
      { assign: true },
    )

    await click(wrapper, 'action-assign')

    expect(alerts(wrapper)).toContain('Something new happened.')
  })
})
