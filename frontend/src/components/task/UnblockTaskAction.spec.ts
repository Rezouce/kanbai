import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import UnblockTaskAction from './UnblockTaskAction.vue'
import { unblockTask } from '../../api/tasks'

vi.mock('../../api/tasks', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../../api/tasks')>()
  return { ...actual, unblockTask: vi.fn() }
})

/**
 * TASK 194: the consequences shown by the unblocking dialog depend on the case (texts of
 * consequencesOf('unblock', ...) in sensitiveOperations.ts).
 *
 * UI contract:
 * - [data-testid="unblock-consequences"] (one <li> per line) is always shown and holds the common
 *   consequence « La tâche « <titre> » sera débloquée. », and nothing about an assignment;
 * - the current developer is already assigned (simple unblocking): no other consequence, in
 *   particular no « Vous serez assigné / ajouté »;
 * - otherwise each choice announces its own consequence, next to its button:
 *   - [data-testid="unblock-consequence-self"]: « Vous serez ajouté aux assignés. »;
 *   - [data-testid="unblock-consequence-replace_first"] (only when replacing is offered):
 *     « <premier assigné> sera retiré des assignés et remplacé par vous. », whatever the number
 *     of assignees (a single one included).
 */

const TITLE = 'Login page'
const ME = 9

function mountAction(assignees: { id: number; name: string }[], currentDeveloperId: number | null = ME): VueWrapper {
  return mount(UnblockTaskAction, {
    props: { taskId: 7, taskTitle: TITLE, assignees, currentDeveloperId },
  })
}

async function openDialog(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="action-unblock"]').trigger('click')
  await flushPromises()
}

function lines(wrapper: VueWrapper): string[] {
  return wrapper.get('[data-testid="unblock-consequences"]').findAll('li').map((li) => li.text())
}

describe('UnblockTaskAction: consequences (TASK 194)', () => {
  beforeEach(() => {
    vi.mocked(unblockTask).mockReset()
  })

  it('announces only the unblocking to a developer who is already assigned', async () => {
    const wrapper = mountAction([
      { id: ME, name: 'Me' },
      { id: 2, name: 'Bob' },
    ])
    await openDialog(wrapper)

    expect(lines(wrapper)).toEqual(['La tâche « Login page » sera débloquée.'])
    expect(wrapper.find('[data-testid="unblock-consequence-self"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="unblock-consequence-replace_first"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="unblock-dialog"]').text()).not.toMatch(/vous serez (assigné|ajouté)/i)
    expect(wrapper.find('[data-testid="unblock-confirm"]').exists()).toBe(true)
  })

  it('announces that the choice « M\'assigner » adds the developer to the assignees', async () => {
    const wrapper = mountAction([{ id: 2, name: 'Xavier' }])
    await openDialog(wrapper)

    expect(lines(wrapper)).toEqual(['La tâche « Login page » sera débloquée.'])
    expect(wrapper.get('[data-testid="unblock-consequence-self"]').text()).toBe('Vous serez ajouté aux assignés.')
  })

  it('announces the removal of the single assignee for the choice « Remplacer le premier assigné »', async () => {
    const wrapper = mountAction([{ id: 2, name: 'Xavier' }])
    await openDialog(wrapper)

    expect(wrapper.get('[data-testid="unblock-consequence-replace_first"]').text()).toBe(
      'Xavier sera retiré des assignés et remplacé par vous.',
    )
  })

  it('names the first assignee as the replaced one when there are several assignees', async () => {
    const wrapper = mountAction([
      { id: 2, name: 'Carol' },
      { id: 3, name: 'Dan' },
    ])
    await openDialog(wrapper)

    expect(wrapper.get('[data-testid="unblock-consequence-replace_first"]').text()).toBe(
      'Carol sera retiré des assignés et remplacé par vous.',
    )
  })

  it('does not announce a replacement on a task without assignees', async () => {
    const wrapper = mountAction([])
    await openDialog(wrapper)

    expect(wrapper.get('[data-testid="unblock-consequence-self"]').text()).toBe('Vous serez ajouté aux assignés.')
    expect(wrapper.find('[data-testid="unblock-consequence-replace_first"]').exists()).toBe(false)
  })
})
