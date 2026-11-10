import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintTaskSelection from './SprintTaskSelection.vue'

/**
 * TASK 121: SprintTaskSelection.vue refuses a bound that is not Ready for work (the server answers
 * 422 for it).
 *
 * - Clicking a task not Ready for work shows [data-testid="sprint-selection-bound-error"], an
 *   explicit message naming the task (its title) and saying it is not Ready for work. Nothing is
 *   selected, [data-testid="sprint-selection-continue"] stays disabled and continue is never
 *   emitted. The "selects nothing" message ([data-testid="sprint-selection-empty"]) is not shown
 *   in its place.
 * - Clicking a Ready task afterwards clears the error and selects as before (selectUpTo).
 * - New items (reorder) clear the error too.
 */

const items = [
  { id: 1, title: 'One', readyForWork: true, status: 'todo' },
  { id: 2, title: 'Two', readyForWork: true, status: 'in_progress' },
  { id: 3, title: 'Three', readyForWork: false, status: 'todo' },
  { id: 4, title: 'Four', readyForWork: true, status: 'todo' },
]

const selected = (wrapper: ReturnType<typeof mount>) =>
  wrapper.findAll('[data-selected="true"]').map((row) => row.attributes('data-testid'))

const boundError = (wrapper: ReturnType<typeof mount>) => wrapper.find('[data-testid="sprint-selection-bound-error"]')

describe('SprintTaskSelection with a bound not Ready for work', () => {
  it('shows an explicit error and selects nothing', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-3"]').trigger('click')

    expect(boundError(wrapper).exists()).toBe(true)
    expect(boundError(wrapper).text()).toMatch(/pas Ready for work/i)
    expect(boundError(wrapper).text()).toContain('Three')
    expect(selected(wrapper)).toEqual([])
    expect(wrapper.find('[data-testid="sprint-selection-empty"]').exists()).toBe(false)
  })

  it('does not send the selection', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-3"]').trigger('click')
    const continueButton = wrapper.get('[data-testid="sprint-selection-continue"]')
    await continueButton.trigger('click')

    expect(continueButton.attributes('disabled')).toBeDefined()
    expect(wrapper.emitted('continue')).toBeUndefined()
  })

  it('does not keep a previous selection when a not-ready task is clicked', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })

    await wrapper.get('[data-testid="sprint-task-2"]').trigger('click')
    expect(selected(wrapper)).toEqual(['sprint-task-1', 'sprint-task-2'])

    await wrapper.get('[data-testid="sprint-task-3"]').trigger('click')
    await wrapper.get('[data-testid="sprint-selection-continue"]').trigger('click')

    expect(boundError(wrapper).exists()).toBe(true)
    expect(selected(wrapper)).toEqual([])
    expect(wrapper.emitted('continue')).toBeUndefined()
  })

  it('clears the error when a ready task is clicked, the selection rule being unchanged', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })
    await wrapper.get('[data-testid="sprint-task-3"]').trigger('click')

    await wrapper.get('[data-testid="sprint-task-4"]').trigger('click')

    expect(boundError(wrapper).exists()).toBe(false)
    expect(selected(wrapper)).toEqual(['sprint-task-1', 'sprint-task-2'])
    await wrapper.get('[data-testid="sprint-selection-continue"]').trigger('click')
    expect(wrapper.emitted('continue')).toEqual([[[1, 2]]])
  })

  it('clears the error when the backlog is reordered', async () => {
    const wrapper = mount(SprintTaskSelection, { props: { items } })
    await wrapper.get('[data-testid="sprint-task-3"]').trigger('click')

    await wrapper.setProps({ items: [items[1], items[0], items[2], items[3]] })

    expect(boundError(wrapper).exists()).toBe(false)
  })
})
