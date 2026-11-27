import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintClosingPreparation from './SprintClosingPreparation.vue'

/**
 * TASK 146, adapted by TASK 175: SprintClosingPreparation emits change on every modification of an
 * entry (done, remaining or comment), with the current entries (the shape sent to the server), for
 * the parent to invalidate a previous server check and have the server check the new entries. The
 * initial (prefilled) entries are emitted once on mount, for the server to check them right away.
 */

const items = [{ id: 1, title: 'Task 1', assignees: [] as { id: number; name: string; avatar: string | null }[], status: 'in_progress', plannedStoryPoints: 3, initialTotalStoryPoints: 5 }]

/** Component change events (with the entries), not the native DOM change events bubbling to the root. */
const changes = (wrapper: ReturnType<typeof mount>) => (wrapper.emitted('change') ?? []).filter((args) => Array.isArray(args[0]))

describe('SprintClosingPreparation: change event (TASK 146)', () => {
  it('emits the initial entries once on mount', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: { items: [...items, { id: 2, title: 'Task 2', assignees: [], status: 'todo', plannedStoryPoints: 2, initialTotalStoryPoints: 2 }] },
    })

    expect(changes(wrapper)).toEqual([
      [
        [
          { taskId: 1, doneStoryPoints: null, remainingStoryPoints: null, comment: null },
          { taskId: 2, doneStoryPoints: 0, remainingStoryPoints: null, comment: null },
        ],
      ],
    ])
  })

  it('emits change when the done story points are modified', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    await wrapper.get('[data-testid="closing-done-1"]').setValue('3')

    expect(changes(wrapper)).toHaveLength(2)
    expect(changes(wrapper)[1]).toEqual([[{ taskId: 1, doneStoryPoints: 3, remainingStoryPoints: null, comment: null }]])
  })

  it('emits change when the remaining story points are modified', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('2')

    expect(changes(wrapper)).toHaveLength(2)
    expect(changes(wrapper)[1]).toEqual([[{ taskId: 1, doneStoryPoints: null, remainingStoryPoints: 2, comment: null }]])
  })

  it('emits change when the comment is modified', async () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: { items, checks: [{ taskId: 1, violations: ['comment_required'], storyPointsModified: true, revisedTotalStoryPoints: 6 }] },
    })
    await wrapper.get('[data-testid="closing-done-1"]').setValue('4')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('2')

    await wrapper.get('[data-testid="closing-comment-1"]').setValue('Underestimated')

    // The mount emission, then one per edit.
    expect(changes(wrapper)).toHaveLength(4)
    expect(changes(wrapper)[3]).toEqual([[{ taskId: 1, doneStoryPoints: 4, remainingStoryPoints: 2, comment: 'Underestimated' }]])
  })

  it('does not emit change without modification, beyond the mount emission', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    await wrapper.get('[data-testid="sprint-closing-back"]').trigger('click')
    // New checks of the server are not an edit either.
    await wrapper.setProps({ checks: [{ taskId: 1, violations: ['done_story_points_required'], storyPointsModified: false, revisedTotalStoryPoints: null }] })

    expect(changes(wrapper)).toHaveLength(1)
  })
})
