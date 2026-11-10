import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SprintStartValidation from './SprintStartValidation.vue'

/**
 * TASK 049, adapted by TASK 138: SprintStartValidation.vue, the last step before starting a
 * sprint, displaying the results of POST /api/teams/{id}/sprint-start-validation (see
 * SprintStartValidation.serverResults.spec.ts). The rule itself (App\Domain\Sprint\SprintStartRule:
 * not Ready for work first, then missing required story points; allowed missing story points
 * warn) is checked by tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php.
 *
 * - Prop items: { id, title, plannedStoryPoints, violation, missingStoryPointsWarning }[]
 *   (violation and missingStoryPointsWarning as computed by the server).
 * - Each item is [data-testid="start-item-<id>"]. A task refused by the server shows
 *   [data-testid="start-violation-<id>"] with data-violation = the violation.
 * - When at least one task warns (missingStoryPointsWarning), [data-testid="sprint-missing-sp-warning"]
 *   lists their titles, with a checkbox [data-testid="sprint-missing-sp-confirm"].
 * - [data-testid="sprint-start"] is disabled while a task is refused (whatever the confirmation)
 *   or while the warning is not confirmed; clicking it opens the start confirmation (TASK 111,
 *   ConfirmedAction, see SprintStartValidation.confirmation.spec.ts), whose
 *   [data-testid="confirm-dialog-confirm"] emits start with the confirmation (boolean).
 * - [data-testid="sprint-start-back"] emits back.
 */

type Item = {
  id: number
  title: string
  plannedStoryPoints: number | null
  violation: 'not_ready_for_work' | 'missing_required_story_points' | null
  missingStoryPointsWarning: boolean
}

const item = (id: number, overrides: Partial<Item> = {}): Item => ({
  id,
  title: `Task ${id}`,
  plannedStoryPoints: 3,
  violation: null,
  missingStoryPointsWarning: false,
  ...overrides,
})

const startButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-start"]')

describe('SprintStartValidation', () => {
  it('allows starting valid tasks without missing story points confirmation', async () => {
    const wrapper = mount(SprintStartValidation, { props: { items: [item(1), item(2)] } })

    expect(wrapper.findAll('[data-testid^="start-item-"]')).toHaveLength(2)
    expect(wrapper.find('[data-testid^="start-violation-"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="sprint-missing-sp-warning"]').exists()).toBe(false)
    expect(startButton(wrapper).attributes('disabled')).toBeUndefined()

    await startButton(wrapper).trigger('click')
    // TASK 111: the start is confirmed in a prompt first.
    expect(wrapper.emitted('start')).toBeUndefined()
    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('start')).toEqual([[false]])
  })

  it('warns about tasks without story points and requires a confirmation', async () => {
    const items = [item(1), item(2, { plannedStoryPoints: null, missingStoryPointsWarning: true })]
    const wrapper = mount(SprintStartValidation, { props: { items } })

    const warning = wrapper.get('[data-testid="sprint-missing-sp-warning"]')
    expect(warning.text()).toContain('Task 2')
    expect(warning.text()).not.toContain('Task 1')
    expect(startButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
    expect(startButton(wrapper).attributes('disabled')).toBeUndefined()

    await startButton(wrapper).trigger('click')
    expect(wrapper.emitted('start')).toBeUndefined()
    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('start')).toEqual([[true]])
  })

  it('refuses tasks not allowed even with a confirmation', async () => {
    const items = [
      item(1, { violation: 'not_ready_for_work' }),
      item(2, { plannedStoryPoints: null, violation: 'missing_required_story_points' }),
      item(3, { plannedStoryPoints: null, missingStoryPointsWarning: true }),
    ]
    const wrapper = mount(SprintStartValidation, { props: { items } })

    expect(wrapper.get('[data-testid="start-violation-1"]').attributes('data-violation')).toBe('not_ready_for_work')
    expect(wrapper.get('[data-testid="start-violation-2"]').attributes('data-violation')).toBe('missing_required_story_points')
    expect(wrapper.find('[data-testid="start-violation-3"]').exists()).toBe(false)

    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
    expect(startButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('goes back', async () => {
    const wrapper = mount(SprintStartValidation, { props: { items: [item(1)] } })

    await wrapper.get('[data-testid="sprint-start-back"]').trigger('click')

    expect(wrapper.emitted('back')).toHaveLength(1)
  })
})
