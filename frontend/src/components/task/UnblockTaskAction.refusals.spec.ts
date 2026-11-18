import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import UnblockTaskAction from './UnblockTaskAction.vue'
import { unblockTask } from '../../api/tasks'
import { ApiError } from '../../api/http'

vi.mock('../../api/tasks', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../../api/tasks')>()
  return { ...actual, unblockTask: vi.fn() }
})

/**
 * TASK 199: a refusal of the unblocking carrying a known `code` is shown in French
 * (apiErrorLabel of frenchDisplay.ts, with the task title), never with the English server message;
 * the server message stays the fallback for an unknown code.
 * Scenario: the task was archived while the dialog was open.
 */

const ME = 9

function mountAction(): VueWrapper {
  return mount(UnblockTaskAction, {
    props: { taskId: 7, taskTitle: 'Login page', assignees: [{ id: ME, name: 'Me' }], currentDeveloperId: ME },
  })
}

async function confirm(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="action-unblock"]').trigger('click')
  await flushPromises()
  await wrapper.get('[data-testid="unblock-confirm"]').trigger('click')
  await flushPromises()
}

describe('UnblockTaskAction: translated refusals (TASK 199)', () => {
  beforeEach(() => {
    vi.mocked(unblockTask).mockReset()
  })

  it('shows a task_archived refusal in French, with the task title', async () => {
    vi.mocked(unblockTask).mockRejectedValue(new ApiError('Task "Login page" is archived: it is read only.', 409, 'task_archived'))
    const wrapper = mountAction()

    await confirm(wrapper)

    expect(wrapper.get('[data-testid="unblock-dialog"] [role="alert"]').text()).toBe(
      'La tâche « Login page » est archivée : elle est en lecture seule.',
    )
  })

  it('keeps the server message for an unknown code', async () => {
    vi.mocked(unblockTask).mockRejectedValue(new ApiError('Something new happened.', 409, 'some_future_code'))
    const wrapper = mountAction()

    await confirm(wrapper)

    expect(wrapper.get('[data-testid="unblock-dialog"] [role="alert"]').text()).toBe('Something new happened.')
  })
})
