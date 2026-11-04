import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintTaskSelection from './SprintTaskSelection.vue'

/**
 * TASK 045: SprintTaskSelection.vue, the task selection step of the sprint start.
 *
 * - Props: items (the whole team backlog in order: { id, title, readyForWork, status }).
 *   Done tasks are not listed.
 * - Each task is a row [data-testid="sprint-task-<id>"]; clicking it sets the bound and the
 *   selection is the one of selectUpTo(). Selected rows have data-selected="true".
 * - [data-testid="sprint-selection-continue"] is disabled until at least one task is selected;
 *   clicking it emits continue with the selected ids. A bound selecting nothing shows
 *   [data-testid="sprint-selection-empty"].
 * - Reordering before selecting: [data-testid="move-up-<id>"] / [data-testid="move-down-<id>"]
 *   emit move(taskId, { beforeTaskId } | { afterTaskId }) with the previous / next listed task;
 *   disabled on the first / last row. New items reset the selection.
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

describe('SprintTaskSelection', () => {
  it('lists the backlog without the Done tasks, nothing selected', () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    expect(wrapper.find('[data-testid="sprint-task-9"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid^="sprint-task-"]')).toHaveLength(4)
    expect(selected(wrapper)).toEqual([])
    expect(wrapper.get('[data-testid="sprint-selection-continue"]').attributes('disabled')).toBeDefined()
  })

  it('selects the clicked task and the ready tasks above it, up to the first not-ready one', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-4"]').trigger('click')

    expect(selected(wrapper)).toEqual(['sprint-task-1', 'sprint-task-2'])
    expect(wrapper.get('[data-testid="sprint-selection-continue"]').attributes('disabled')).toBeUndefined()
  })

  it('emits continue with the selected ids', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-2"]').trigger('click')
    await wrapper.get('[data-testid="sprint-selection-continue"]').trigger('click')

    expect(wrapper.emitted('continue')).toEqual([[[1, 2]]])
  })

  it('cannot continue when the bound selects nothing', async () => {
    const wrapper = mount(SprintTaskSelection, {
      props: { items: [{ id: 3, title: 'Three', readyForWork: false, status: 'todo' }, items[0]] },
    })

    await wrapper.get('[data-testid="sprint-task-1"]').trigger('click')

    expect(selected(wrapper)).toEqual([])
    expect(wrapper.find('[data-testid="sprint-selection-empty"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="sprint-selection-continue"]').attributes('disabled')).toBeDefined()
  })

  it('emits move to reorder the backlog, skipping Done tasks', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="move-up-3"]').trigger('click')
    await wrapper.get('[data-testid="move-down-2"]').trigger('click')

    expect(wrapper.emitted('move')).toEqual([
      [3, { beforeTaskId: 2 }],
      [2, { afterTaskId: 3 }],
    ])
    expect(wrapper.get('[data-testid="move-up-1"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="move-down-4"]').attributes('disabled')).toBeDefined()
  })

  it('resets the selection when the backlog is reordered', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })
    await wrapper.get('[data-testid="sprint-task-2"]').trigger('click')

    await wrapper.setProps({ items: [items[1], items[0], items[3], items[4]] })

    expect(selected(wrapper)).toEqual([])
  })
})
