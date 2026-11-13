import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintPreparation from './SprintPreparation.vue'

/**
 * TASK 048, adapted by TASK 138: capacity warning in SprintPreparation.vue (TASK 046), as
 * computed by the server (see SprintPreparation.serverCapacity.spec.ts for the full contract).
 *
 * - Optional prop capacity: the "capacity" of POST /api/teams/{id}/sprint-preparation
 *   ({ averageDoneStoryPoints, deviationPercent, thresholdPercent, warning }; absent = null =
 *   no warning). The rule (deviation strictly above 10 %, never without a usable average) is
 *   checked by tests/Functional/SprintCapacityWarning/SprintCapacityWarningApiTest.php and
 *   tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php.
 * - When capacity.warning holds, [data-testid="sprint-capacity-warning"] is shown (mentioning the
 *   average) with a checkbox [data-testid="sprint-capacity-confirm"];
 *   [data-testid="sprint-preparation-continue"] stays disabled until it is checked. Without
 *   warning, neither is rendered.
 * - continue still emits only the planned values: it can only be emitted once the warning, if
 *   any, is confirmed (the parent then sends confirmCapacityWarning: true).
 */

const items = [
  { id: 1, title: 'One', estimatedStoryPoints: 6, plannedStoryPoints: 6, violation: null },
  { id: 2, title: 'Two', estimatedStoryPoints: 6, plannedStoryPoints: 6, violation: null },
]

const continueButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-preparation-continue"]')

describe('SprintPreparation capacity warning', () => {
  it('shows nothing without history', () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 12 } })

    expect(wrapper.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('shows nothing with a zero average or a deviation of at most 10 %', async () => {
    // Server answers: average 0 (no deviation), then planned 12 against 11 (about 9 %).
    const zero = mount(SprintPreparation, {
      props: { items, total: 12, capacity: { averageDoneStoryPoints: 0, deviationPercent: null, thresholdPercent: 10, warning: false } },
    })
    expect(zero.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)

    const close = mount(SprintPreparation, {
      props: { items, total: 12, capacity: { averageDoneStoryPoints: 11, deviationPercent: 9, thresholdPercent: 10, warning: false } },
    })
    expect(close.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)
    expect(continueButton(close).attributes('disabled')).toBeUndefined()
  })

  it('requires a confirmation above 10 %', async () => {
    const wrapper = mount(SprintPreparation, {
      props: { items, total: 12, capacity: { averageDoneStoryPoints: 10, deviationPercent: 20, thresholdPercent: 10, warning: true } },
    })

    const warning = wrapper.get('[data-testid="sprint-capacity-warning"]')
    expect(warning.text()).toContain('10')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="sprint-capacity-confirm"]').setValue(true)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()

    await continueButton(wrapper).trigger('click')
    expect(wrapper.emitted('continue')).toEqual([[{ 1: 6, 2: 6 }]])
  })

  it('follows the planned values (through the server)', async () => {
    const wrapper = mount(SprintPreparation, {
      props: { items, total: 12, capacity: { averageDoneStoryPoints: 10, deviationPercent: 20, thresholdPercent: 10, warning: true } },
    })

    await wrapper.get('[data-testid="planned-2"]').setValue('4')
    // The new values go to the parent, which asks the server and passes its answer (10 against 10).
    expect(wrapper.emitted('change')).toEqual([[{ 1: 6, 2: 4 }]])
    await wrapper.setProps({ capacity: { averageDoneStoryPoints: 10, deviationPercent: 0, thresholdPercent: 10, warning: false } })

    expect(wrapper.find('[data-testid="sprint-capacity-warning"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })
})
