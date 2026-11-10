import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SprintStartValidation from './SprintStartValidation.vue'

/**
 * TASK 049: SprintStartValidation.vue, the last step before starting a sprint.
 *
 * - Prop items: { id, title, estimatedStoryPoints, plannedStoryPoints, storyPointsRequired,
 *   readyForWork }[] (from the preparation step or POST /api/teams/{id}/sprint-start-validation).
 * - Each item is [data-testid="start-item-<id>"]. A task refused by startValidation.ts shows
 *   [data-testid="start-violation-<id>"] with data-violation = the violation.
 * - When at least one task warns (warnsMissingStoryPoints), [data-testid="sprint-missing-sp-warning"]
 *   lists their titles, with a checkbox [data-testid="sprint-missing-sp-confirm"].
 * - [data-testid="sprint-start"] is disabled while a task is refused (whatever the confirmation)
 *   or while the warning is not confirmed; clicking it opens the start confirmation (TASK 111,
 *   ConfirmedAction, see SprintStartValidation.confirmation.spec.ts), whose
 *   [data-testid="confirm-dialog-confirm"] emits start with the confirmation (boolean).
 * - [data-testid="sprint-start-back"] emits back.
 */

const item = (id: number, overrides: Record<string, unknown> = {}) => ({
  id,
  title: `Task ${id}`,
  estimatedStoryPoints: 3,
  plannedStoryPoints: 3,
  storyPointsRequired: true,
  readyForWork: true,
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
    const items = [item(1), item(2, { storyPointsRequired: false, estimatedStoryPoints: null, plannedStoryPoints: null })]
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
      item(1, { readyForWork: false }),
      item(2, { plannedStoryPoints: null }),
      item(3, { storyPointsRequired: false, plannedStoryPoints: null }),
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
