import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintClosingPreparation from './SprintClosingPreparation.vue'

/**
 * TASK 052: SprintClosingPreparation.vue, the sprint closing page (first click on "Terminer sprint").
 *
 * - Prop items: { id, title, assignees: string[] (names), status: 'todo' | 'in_progress' | 'done',
 *   plannedStoryPoints: number | null, initialTotalStoryPoints: number | null }[] (from GET
 *   /api/teams/{id}/active-sprint/closing): only the tasks of the sprint, shown in the given order.
 * - Each item is [data-testid="closing-item-<id>"] showing the title, the assignee names, and
 *   [data-testid="closing-status-<id>"] (status), [data-testid="closing-planned-<id>"] and
 *   [data-testid="closing-initial-<id>"] (the value, or "-" when null).
 * - Inputs (type number, empty = null): [data-testid="closing-done-<id>"] and
 *   [data-testid="closing-remaining-<id>"]. [data-testid="closing-revised-<id>"] shows
 *   revisedTotal() of closingEntry.ts, or "-" when null.
 * - Each violation of closingViolations() (Done = status 'done') is a
 *   [data-testid="closing-violation-<id>"] element with data-violation = the violation.
 * - [data-testid="sprint-closing-submit"] is disabled while any item has a violation; clicking it
 *   emits submit with [{ taskId, doneStoryPoints, remainingStoryPoints }] in the items order.
 * - [data-testid="sprint-closing-back"] emits back.
 */

const item = (id: number, overrides: Record<string, unknown> = {}) => ({
  id,
  title: `Task ${id}`,
  assignees: [] as string[],
  status: 'in_progress',
  plannedStoryPoints: 3,
  initialTotalStoryPoints: 5,
  ...overrides,
})

const submitButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-closing-submit"]')
const violations = (wrapper: ReturnType<typeof mount>, id: number) =>
  wrapper.findAll(`[data-testid="closing-violation-${id}"]`).map((element) => element.attributes('data-violation'))

describe('SprintClosingPreparation', () => {
  it('shows the tasks of the sprint with their initial values', () => {
    const items = [
      item(1, { title: 'Login page', assignees: ['Alice', 'Bob'], status: 'in_progress' }),
      item(2, { status: 'done', plannedStoryPoints: null, initialTotalStoryPoints: null }),
    ]
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    expect(wrapper.findAll('[data-testid^="closing-item-"]')).toHaveLength(2)
    const first = wrapper.get('[data-testid="closing-item-1"]')
    expect(first.text()).toContain('Login page')
    expect(first.text()).toContain('Alice')
    expect(first.text()).toContain('Bob')
    expect(wrapper.get('[data-testid="closing-status-1"]').text()).toContain('in_progress')
    expect(wrapper.get('[data-testid="closing-planned-1"]').text()).toBe('3')
    expect(wrapper.get('[data-testid="closing-initial-1"]').text()).toBe('5')
    expect(wrapper.get('[data-testid="closing-status-2"]').text()).toContain('done')
    expect(wrapper.get('[data-testid="closing-planned-2"]').text()).toBe('-')
    expect(wrapper.get('[data-testid="closing-initial-2"]').text()).toBe('-')
    expect(wrapper.get('[data-testid="closing-revised-1"]').text()).toBe('-')
  })

  it('requires the values before submitting', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items: [item(1), item(2, { status: 'done' })] } })

    expect(violations(wrapper, 1)).toEqual(['done_story_points_required', 'remaining_story_points_required'])
    expect(violations(wrapper, 2)).toEqual(['done_story_points_required'])
    expect(submitButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="closing-done-1"]').setValue('2')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('0')
    await wrapper.get('[data-testid="closing-done-2"]').setValue('0')
    await wrapper.get('[data-testid="closing-remaining-2"]').setValue('1')

    expect(violations(wrapper, 1)).toEqual(['remaining_story_points_not_positive'])
    expect(violations(wrapper, 2)).toEqual(['remaining_story_points_not_zero'])
    expect(submitButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('computes the revised total and submits valid entries, above the initial total too', async () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: { items: [item(1), item(2, { status: 'done' }), item(3, { initialTotalStoryPoints: null })] },
    })

    await wrapper.get('[data-testid="closing-done-1"]').setValue('4')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('6.5')
    await wrapper.get('[data-testid="closing-done-2"]').setValue('0')
    await wrapper.get('[data-testid="closing-remaining-2"]').setValue('0')
    await wrapper.get('[data-testid="closing-done-3"]').setValue('1')
    await wrapper.get('[data-testid="closing-remaining-3"]').setValue('2')

    expect(wrapper.get('[data-testid="closing-revised-1"]').text()).toBe('10.5')
    expect(wrapper.get('[data-testid="closing-revised-2"]').text()).toBe('0')
    expect(wrapper.get('[data-testid="closing-revised-3"]').text()).toBe('3')
    expect(wrapper.find('[data-testid^="closing-violation-"]').exists()).toBe(false)
    expect(submitButton(wrapper).attributes('disabled')).toBeUndefined()

    await submitButton(wrapper).trigger('click')
    expect(wrapper.emitted('submit')).toEqual([
      [
        [
          { taskId: 1, doneStoryPoints: 4, remainingStoryPoints: 6.5 },
          { taskId: 2, doneStoryPoints: 0, remainingStoryPoints: 0 },
          { taskId: 3, doneStoryPoints: 1, remainingStoryPoints: 2 },
        ],
      ],
    ])
  })

  it('goes back', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items: [item(1)] } })

    await wrapper.get('[data-testid="sprint-closing-back"]').trigger('click')

    expect(wrapper.emitted('back')).toHaveLength(1)
  })
})
