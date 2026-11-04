import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintPreparation from './SprintPreparation.vue'

/**
 * TASK 048: capacity warning in SprintPreparation.vue (TASK 046).
 *
 * - New optional prop averageDoneStoryPoints (number | null, the averageDoneStoryPoints of
 *   GET /api/teams/{id}/sprint-capacity-history; absent = null).
 * - When isCapacityWarning(planned total, average) holds, [data-testid="sprint-capacity-warning"]
 *   is shown (mentioning the average) with a checkbox [data-testid="sprint-capacity-confirm"];
 *   [data-testid="sprint-preparation-continue"] stays disabled until it is checked. Without
 *   warning, neither is rendered.
 * - continue still emits only the planned values: it can only be emitted once the warning, if
 *   any, is confirmed (the parent then sends confirmCapacityWarning: true).
 */

const items = [
  { id: 1, title: 'One', estimatedStoryPoints: 6, storyPointsRequired: false },
  { id: 2, title: 'Two', estimatedStoryPoints: 6, storyPointsRequired: false },
]

const continueButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-preparation-continue"]')

describe('SprintPreparation capacity warning', () => {
  it('shows nothing without history', () => {
    const wrapper = mount(SprintPreparation, { props: { items } })

    expect(wrapper.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('shows nothing with a zero average or a deviation of at most 10 %', async () => {
    const zero = mount(SprintPreparation, { props: { items, averageDoneStoryPoints: 0 } })
    expect(zero.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)

    const close = mount(SprintPreparation, { props: { items, averageDoneStoryPoints: 11 } })
    await close.get('[data-testid="planned-2"]').setValue('6.1')
    expect(close.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)
    expect(continueButton(close).attributes('disabled')).toBeUndefined()
  })

  it('requires a confirmation above 10 %', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, averageDoneStoryPoints: 10 } })

    const warning = wrapper.get('[data-testid="sprint-capacity-warning"]')
    expect(warning.text()).toContain('10')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="sprint-capacity-confirm"]').setValue(true)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()

    await continueButton(wrapper).trigger('click')
    expect(wrapper.emitted('continue')).toEqual([[{ 1: 6, 2: 6 }]])
  })

  it('follows the planned values', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, averageDoneStoryPoints: 10 } })

    await wrapper.get('[data-testid="planned-2"]').setValue('4')

    expect(wrapper.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })
})
