import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintPreparation from './SprintPreparation.vue'

/**
 * TASK 046: SprintPreparation.vue, the preparation step of the sprint start (after the task
 * selection).
 *
 * - Props: items (the selected tasks, in order: { id, title, estimatedStoryPoints,
 *   storyPointsRequired }), planned (optional Record<taskId, number | null>, the values already
 *   entered before going back to the selection). Initial values: initialPlanned(items, planned).
 * - Each task is a row [data-testid="sprint-prep-<id>"] showing its title and its estimate in
 *   [data-testid="estimated-<id>"]; the planned value is the number input
 *   [data-testid="planned-<id>"] (an empty input = null).
 * - A value refused by checkPlanned() shows [data-testid="planned-error-<id>"] with
 *   data-violation="<violation>".
 * - [data-testid="sprint-planned-total"] shows plannedTotal() of the current values.
 * - [data-testid="sprint-preparation-back"] emits back with the current values (Record).
 * - [data-testid="sprint-preparation-continue"] is disabled while a value is refused; clicking it
 *   emits continue with the current values (Record).
 */

const items = [
  { id: 1, title: 'One', estimatedStoryPoints: 3, storyPointsRequired: true },
  { id: 2, title: 'Two', estimatedStoryPoints: 2.5, storyPointsRequired: false },
  { id: 3, title: 'Three', estimatedStoryPoints: null, storyPointsRequired: false },
]

const input = (wrapper: ReturnType<typeof mount>, id: number) =>
  wrapper.get(`[data-testid="planned-${id}"]`).element as HTMLInputElement

const continueButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-preparation-continue"]')

describe('SprintPreparation', () => {
  it('lists each selected task with its estimate', () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    expect(wrapper.findAll('[data-testid^="sprint-prep-"]')).toHaveLength(3)
    expect(wrapper.get('[data-testid="sprint-prep-1"]').text()).toContain('One')
    expect(wrapper.get('[data-testid="estimated-2"]').text()).toContain('2.5')
  })

  it('prefills the planned values with the estimate and shows the total', () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    expect(input(wrapper, 1).value).toBe('3')
    expect(input(wrapper, 2).value).toBe('2.5')
    expect(input(wrapper, 3).value).toBe('')
    expect(wrapper.get('[data-testid="sprint-planned-total"]').text()).toContain('5.5')
    expect(wrapper.find('[data-testid^="planned-error-"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('updates the total when a value changes', async () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    await wrapper.get('[data-testid="planned-1"]').setValue('1.5')

    expect(wrapper.get('[data-testid="sprint-planned-total"]').text()).toContain('4')
  })

  it('refuses a negative value', async () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    await wrapper.get('[data-testid="planned-2"]').setValue('-1')

    expect(wrapper.get('[data-testid="planned-error-2"]').attributes('data-violation')).toBe('negative')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('refuses a value above the estimate', async () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    await wrapper.get('[data-testid="planned-1"]').setValue('3.5')

    expect(wrapper.get('[data-testid="planned-error-1"]').attributes('data-violation')).toBe('exceeds_estimate')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('accepts an empty value only when the rules allow it', async () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    await wrapper.get('[data-testid="planned-2"]').setValue('')
    expect(wrapper.find('[data-testid="planned-error-2"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()

    await wrapper.get('[data-testid="planned-1"]').setValue('')
    expect(wrapper.get('[data-testid="planned-error-1"]').attributes('data-violation')).toBe('missing')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('emits continue with the current values', async () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    await wrapper.get('[data-testid="planned-2"]').setValue('1')
    await continueButton(wrapper).trigger('click')

    expect(wrapper.emitted('continue')).toEqual([[{ 1: 3, 2: 1, 3: null }]])
  })

  it('goes back to the selection with the entered values', async () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    await wrapper.get('[data-testid="planned-1"]').setValue('2')
    await wrapper.get('[data-testid="planned-2"]').setValue('')
    await wrapper.get('[data-testid="sprint-preparation-back"]').trigger('click')

    expect(wrapper.emitted('back')).toEqual([[{ 1: 2, 2: null, 3: null }]])
  })

  it('restores the values entered before going back', () => {
    const wrapper = mount(SprintPreparation, { props: { items, planned: { 1: 2, 2: null, 9: 4 } } })

    expect(input(wrapper, 1).value).toBe('2')
    expect(input(wrapper, 2).value).toBe('')
    expect(input(wrapper, 3).value).toBe('')
    expect(wrapper.get('[data-testid="sprint-planned-total"]').text()).toContain('2')
  })
})
