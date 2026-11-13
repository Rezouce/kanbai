import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintClosingPreparation from './SprintClosingPreparation.vue'

/**
 * TASK 146: SprintClosingPreparation emits change (no payload) on every modification of an entry
 * (done, remaining or comment), for the parent to invalidate a previous server check.
 */

const items = [{ id: 1, title: 'Task 1', assignees: [] as string[], status: 'in_progress', plannedStoryPoints: 3, initialTotalStoryPoints: 5 }]

/** Component change events (no payload), not the native DOM change events bubbling to the root. */
const changes = (wrapper: ReturnType<typeof mount>) => (wrapper.emitted('change') ?? []).filter((args) => args.length === 0).length

describe('SprintClosingPreparation: change event (TASK 146)', () => {
  it('emits change when the done story points are modified', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    await wrapper.get('[data-testid="closing-done-1"]').setValue('3')

    expect(changes(wrapper)).toBe(1)
  })

  it('emits change when the remaining story points are modified', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('2')

    expect(changes(wrapper)).toBe(1)
  })

  it('emits change when the comment is modified', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })
    await wrapper.get('[data-testid="closing-done-1"]').setValue('4')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('2')

    await wrapper.get('[data-testid="closing-comment-1"]').setValue('Underestimated')

    expect(changes(wrapper)).toBe(3)
  })

  it('does not emit change without modification', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    await wrapper.get('[data-testid="sprint-closing-back"]').trigger('click')

    expect(changes(wrapper)).toBe(0)
  })
})
