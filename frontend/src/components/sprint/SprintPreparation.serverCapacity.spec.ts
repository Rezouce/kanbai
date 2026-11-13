import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintPreparation from './SprintPreparation.vue'

/**
 * TASK 138: SprintPreparation.vue displays the capacity check computed by the server
 * (the "capacity" of POST /api/teams/{id}/sprint-preparation, see
 * tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php); it computes no deviation and
 * knows no threshold.
 *
 * Contract:
 * - Prop averageDoneStoryPoints is replaced by the optional prop capacity:
 *   { averageDoneStoryPoints: number | null, deviationPercent: number | null,
 *     thresholdPercent: number, warning: boolean } | null (absent or null = no warning).
 * - [data-testid="sprint-capacity-warning"] is shown if and only if capacity.warning is true,
 *   whatever the planned total; its paragraph reads "Le total prévu (<total prop, TASK 175>)
 *   s'écarte de plus de <thresholdPercent> % de la capacité moyenne des derniers sprints
 *   (<averageDoneStoryPoints>)." with the checkbox [data-testid="sprint-capacity-confirm"]
 *   ("Continuer quand même"); [data-testid="sprint-preparation-continue"] is disabled until it is
 *   checked (and while a planned value is invalid, as before).
 * - New event change [planned: Record<number, number | null>]: emitted on every input with all
 *   the current values (same shape as continue), for the parent to ask the server again
 *   (POST sprint-preparation) and pass the new capacity. back and continue are unchanged.
 */

const items = [
  { id: 1, title: 'One', estimatedStoryPoints: 6, plannedStoryPoints: 6, violation: null },
  { id: 2, title: 'Two', estimatedStoryPoints: 6, plannedStoryPoints: 6, violation: null },
]

type Capacity = { averageDoneStoryPoints: number | null; deviationPercent: number | null; thresholdPercent: number; warning: boolean }

const capacity = (overrides: Partial<Capacity> = {}): Capacity => ({
  averageDoneStoryPoints: 10,
  deviationPercent: 20,
  thresholdPercent: 10,
  warning: true,
  ...overrides,
})

const normalized = (text: string): string => text.replace(/\s+/g, ' ').trim()
const warningOf = (wrapper: ReturnType<typeof mount>) => wrapper.find('[data-testid="sprint-capacity-warning"]')
const continueButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-preparation-continue"]')

describe('SprintPreparation: capacity check of the server (TASK 138)', () => {
  it('shows nothing without capacity', () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 12 } })

    expect(warningOf(wrapper).exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('shows the warning of the server with its threshold and average', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 12, capacity: capacity() } })

    expect(normalized(warningOf(wrapper).get('p').text())).toBe(
      "Le total prévu (12) s'écarte de plus de 10 % de la capacité moyenne des derniers sprints (10).",
    )
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="sprint-capacity-confirm"]').setValue(true)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()

    await continueButton(wrapper).trigger('click')
    expect(wrapper.emitted('continue')).toEqual([[{ 1: 6, 2: 6 }]])
  })

  it('takes the threshold from the server', () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 12, capacity: capacity({ thresholdPercent: 25 }) } })

    expect(normalized(warningOf(wrapper).get('p').text())).toContain("s'écarte de plus de 25 %")
  })

  it('warns when the server says so, even where no local rule would', () => {
    // 12 planned against an average of 12: no deviation, but the server is the reference.
    const wrapper = mount(SprintPreparation, {
      props: { items, total: 12, capacity: capacity({ averageDoneStoryPoints: 12, deviationPercent: 0, warning: true }) },
    })

    expect(warningOf(wrapper).exists()).toBe(true)
    expect(normalized(warningOf(wrapper).text())).toContain('(12)')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('does not warn when the server says no, even with a large deviation', () => {
    // 12 planned against an average of 1: the server answered no warning.
    const wrapper = mount(SprintPreparation, {
      props: { items, total: 12, capacity: capacity({ averageDoneStoryPoints: 1, deviationPercent: 1100, warning: false }) },
    })

    expect(warningOf(wrapper).exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('follows the capacity given by the parent', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 12, capacity: capacity() } })
    expect(warningOf(wrapper).exists()).toBe(true)

    await wrapper.setProps({ capacity: capacity({ deviationPercent: 0, warning: false }) })
    expect(warningOf(wrapper).exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()

    await wrapper.setProps({ capacity: null })
    expect(warningOf(wrapper).exists()).toBe(false)

    await wrapper.setProps({ capacity: capacity() })
    expect(warningOf(wrapper).exists()).toBe(true)
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('emits change with every current value on each input', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 12, capacity: capacity() } })

    await wrapper.get('[data-testid="planned-2"]').setValue('4')
    await wrapper.get('[data-testid="planned-1"]').setValue('')

    expect(wrapper.emitted('change')).toEqual([[{ 1: 6, 2: 4 }], [{ 1: null, 2: 4 }]])
    // The warning stays the one of the server until the parent passes a new capacity.
    expect(warningOf(wrapper).exists()).toBe(true)
  })
})
