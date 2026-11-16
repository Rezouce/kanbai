import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SprintStartValidation from './SprintStartValidation.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'

/**
 * TASK 163: a task in violation missing_required_story_points is excluded from the start instead
 * of blocking it (the server lists it in "excludedTaskIds" and starts the sprint without it); a
 * task not Ready for work still refuses the start.
 *
 * Contract of SprintStartValidation.vue (on top of SprintStartValidation.spec.ts):
 * - Items gain an optional "excluded" (boolean, default false): true for the tasks of the
 *   server's "excludedTaskIds".
 * - An excluded item is still listed ([data-testid="start-item-<id>"]) and marked
 *   [data-testid="start-excluded-<id>"]; [data-testid="sprint-excluded-tasks"] lists the titles of
 *   the excluded tasks, absent when there is none.
 * - [data-testid="sprint-start"] ignores the violation of an excluded item: it is enabled when no
 *   kept item has a violation, at least one item is kept, and the missing story points warning, if
 *   any, is confirmed.
 * - The start confirmation counts the kept tasks only: consequencesOf('start-sprint', {taskCount:
 *   number of kept items, plannedStoryPoints: total of the kept items, ...}).
 */

type Item = {
  id: number
  title: string
  plannedStoryPoints: number | null
  violation: 'not_ready_for_work' | 'missing_required_story_points' | null
  missingStoryPointsWarning: boolean
  excluded?: boolean
}

const item = (id: number, overrides: Partial<Item> = {}): Item => ({
  id,
  title: `Task ${id}`,
  plannedStoryPoints: 3,
  violation: null,
  missingStoryPointsWarning: false,
  ...overrides,
})

const excluded = (id: number): Item =>
  item(id, { plannedStoryPoints: null, violation: 'missing_required_story_points', excluded: true })

const startButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-start"]')

describe('SprintStartValidation, excluded tasks', () => {
  it('lists the excluded tasks and lets the sprint start without them', async () => {
    const wrapper = mount(SprintStartValidation, {
      props: { items: [item(1, { plannedStoryPoints: 5 }), excluded(2), item(3, { plannedStoryPoints: 2 })], teamName: 'Alpha' },
    })

    expect(wrapper.findAll('[data-testid^="start-item-"]')).toHaveLength(3)
    expect(wrapper.find('[data-testid="start-excluded-2"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="start-excluded-1"]').exists()).toBe(false)
    const list = wrapper.get('[data-testid="sprint-excluded-tasks"]')
    expect(list.text()).toContain('Task 2')
    expect(list.text()).not.toContain('Task 1')
    expect(startButton(wrapper).attributes('disabled')).toBeUndefined()

    await startButton(wrapper).trigger('click')
    await flushPromises()
    const lines = wrapper.findAll('[data-testid="confirm-dialog-consequence"]').map((line) => line.text())
    const expected = consequencesOf('start-sprint', { teamName: 'Alpha', taskCount: 2, plannedStoryPoints: 7, startsAt: new Date() })
    expect(lines[0]).toBe(expected[0])
    expect(lines).toContain('Total prévisionnel : 7 story points.')

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('start')).toEqual([[false]])
  })

  it('does not show the excluded list when no task is excluded', () => {
    const wrapper = mount(SprintStartValidation, { props: { items: [item(1)] } })

    expect(wrapper.find('[data-testid="sprint-excluded-tasks"]').exists()).toBe(false)
  })

  it('refuses a selection whose tasks are all excluded', () => {
    const wrapper = mount(SprintStartValidation, { props: { items: [excluded(1), excluded(2)] } })

    expect(wrapper.get('[data-testid="sprint-excluded-tasks"]').text()).toContain('Task 1')
    expect(startButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('still refuses a task not Ready for work', () => {
    const wrapper = mount(SprintStartValidation, {
      props: { items: [item(1), item(2, { violation: 'not_ready_for_work' }), excluded(3)] },
    })

    expect(wrapper.get('[data-testid="start-violation-2"]').attributes('data-violation')).toBe('not_ready_for_work')
    expect(startButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('still requires the missing story points confirmation of the kept tasks', async () => {
    const wrapper = mount(SprintStartValidation, {
      props: { items: [item(1, { plannedStoryPoints: null, missingStoryPointsWarning: true }), excluded(2)] },
    })

    expect(startButton(wrapper).attributes('disabled')).toBeDefined()
    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
    expect(startButton(wrapper).attributes('disabled')).toBeUndefined()
  })
})
