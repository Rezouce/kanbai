import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintTaskSelection from './SprintTaskSelection.vue'

/**
 * TASK 045, reworked by TASK 175: SprintTaskSelection.vue, the task selection step of the sprint
 * start. The selection rule (App\Domain\Sprint\SprintSelectionBound, TASK 121 included: a bound
 * not Ready for work is refused) is applied by the server only: the component shows the selection
 * and the refusal its parent got from POST /api/teams/{id}/sprint-selection.
 *
 * - Props: items (the whole team backlog in order: { id, title, readyForWork, status }), selected
 *   (optional, default []: the ids selected by the server), error (optional, null by default: the
 *   refusal of the last click, a message).
 * - Done tasks are not listed. Each task is a row [data-testid="sprint-task-<id>"]; clicking it
 *   emits select with its id, whatever its Ready for work flag (no local check, no local
 *   selection). Rows whose id is in selected have data-selected="true".
 * - error, when set, is shown in [data-testid="sprint-selection-bound-error"] (role alert).
 * - [data-testid="sprint-selection-continue"] is disabled while selected is empty; clicking it
 *   emits continue with the selected ids.
 * - Reordering before selecting: [data-testid="move-up-<id>"] / [data-testid="move-down-<id>"]
 *   emit move(taskId, { beforeTaskId } | { afterTaskId }) with the previous / next listed task;
 *   disabled on the first / last row. A move does not emit select.
 */

const items = [
  { id: 1, title: 'One', readyForWork: true, status: 'todo' },
  { id: 2, title: 'Two', readyForWork: true, status: 'in_progress' },
  { id: 9, title: 'Finished', readyForWork: false, status: 'done' },
  { id: 3, title: 'Three', readyForWork: false, status: 'todo' },
  { id: 4, title: 'Four', readyForWork: true, status: 'todo' },
]

const selected = (wrapper: ReturnType<typeof mount>) =>
  wrapper.findAll('[data-selected="true"]').map((row) => row.attributes('data-testid'))

const continueButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-selection-continue"]')

describe('SprintTaskSelection', () => {
  it('lists the backlog without the Done tasks, nothing selected', () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    expect(wrapper.find('[data-testid="sprint-task-9"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid^="sprint-task-"]')).toHaveLength(4)
    expect(selected(wrapper)).toEqual([])
    expect(wrapper.find('[data-testid="sprint-selection-bound-error"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('emits select with the clicked task and selects nothing by itself', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-4"]').trigger('click')

    expect(wrapper.emitted('select')).toEqual([[4]])
    expect(selected(wrapper)).toEqual([])
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('emits select for a task not Ready for work too: the server decides', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-3"]').trigger('click')

    expect(wrapper.emitted('select')).toEqual([[3]])
    expect(wrapper.find('[data-testid="sprint-selection-bound-error"]').exists()).toBe(false)
  })

  it('shows the selection of the server, even one no local rule would make', () => {
    // 1 and 4 around a task not Ready for work: only the server could select this.
    const wrapper = mount(SprintTaskSelection, { props: { items, selected: [1, 4] } })

    expect(selected(wrapper)).toEqual(['sprint-task-1', 'sprint-task-4'])
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('emits continue with the selected ids', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items, selected: [1, 2] } })

    await continueButton(wrapper).trigger('click')

    expect(wrapper.emitted('continue')).toEqual([[[1, 2]]])
  })

  it('shows the refusal of the server', async () => {
    const wrapper = mount(SprintTaskSelection, {
      props: { items, error: "« Three » ne peut pas borner la sélection : Task 3 is not Ready for work." },
    })

    const error = wrapper.get('[data-testid="sprint-selection-bound-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain('Task 3 is not Ready for work.')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.setProps({ error: null })
    expect(wrapper.find('[data-testid="sprint-selection-bound-error"]').exists()).toBe(false)
  })

  it('emits move to reorder the backlog, skipping Done tasks', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="move-up-3"]').trigger('click')
    await wrapper.get('[data-testid="move-down-2"]').trigger('click')

    expect(wrapper.emitted('move')).toEqual([
      [3, { beforeTaskId: 2 }],
      [2, { afterTaskId: 3 }],
    ])
    expect(wrapper.emitted('select')).toBeUndefined()
    expect(wrapper.get('[data-testid="move-up-1"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="move-down-4"]').attributes('disabled')).toBeDefined()
  })
})
