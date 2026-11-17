import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import SprintTaskSelection from './SprintTaskSelection.vue'

/**
 * TASK 187: keyboard accessibility of the sprint task selection (on top of SprintTaskSelection.spec.ts).
 *
 * - Each listed task has a native <button type="button"> [data-testid="select-bound-<id>"], visible
 *   text « Sélectionner jusqu'ici », accessible name « Sélectionner jusqu'ici « <title> » »: it is
 *   focusable and Enter / Space activate it (native button), which emits select with the task id,
 *   once (the row click handler is not triggered a second time).
 * - The reorder buttons « ↑ » / « ↓ » have the accessible names « Monter « <title> » » and
 *   « Descendre « <title> » ».
 */

const items = [
  { id: 1, title: 'One', readyForWork: true, status: 'todo' },
  { id: 9, title: 'Finished', readyForWork: false, status: 'done' },
  { id: 3, title: 'Three', readyForWork: false, status: 'todo' },
]

const mounted: VueWrapper[] = []

function mountAttached(props: Record<string, unknown> = {}) {
  const wrapper = mount(SprintTaskSelection, { props: { items, ...props }, attachTo: document.body })
  mounted.push(wrapper)
  return wrapper
}

describe('SprintTaskSelection: keyboard accessibility (TASK 187)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
  })

  it('offers a focusable « Sélectionner jusqu\'ici » button per listed task', () => {
    const wrapper = mountAttached()

    expect(wrapper.find('[data-testid="select-bound-9"]').exists()).toBe(false)
    for (const [id, title] of [
      [1, 'One'],
      [3, 'Three'],
    ] as const) {
      const button = wrapper.get(`[data-testid="sprint-task-${id}"] [data-testid="select-bound-${id}"]`)
      expect(button.element.tagName).toBe('BUTTON')
      expect(button.attributes('type')).toBe('button')
      expect(button.attributes('disabled')).toBeUndefined()
      expect(button.text()).toBe("Sélectionner jusqu'ici")
      expect(button.attributes('aria-label')).toBe(`Sélectionner jusqu'ici « ${title} »`)

      ;(button.element as HTMLButtonElement).focus()
      expect(document.activeElement).toBe(button.element)
    }
  })

  it('selects the bound with the button (Enter / Space activate a native button), once', async () => {
    const wrapper = mountAttached()

    await wrapper.get('[data-testid="select-bound-3"]').trigger('click')

    expect(wrapper.emitted('select')).toEqual([[3]])
    expect(wrapper.emitted('move')).toBeUndefined()
  })

  it('gives the reorder arrows an accessible name', () => {
    const wrapper = mountAttached()

    expect(wrapper.get('[data-testid="move-up-1"]').attributes('aria-label')).toBe('Monter « One »')
    expect(wrapper.get('[data-testid="move-down-1"]').attributes('aria-label')).toBe('Descendre « One »')
    expect(wrapper.get('[data-testid="move-up-3"]').attributes('aria-label')).toBe('Monter « Three »')
    expect(wrapper.get('[data-testid="move-down-3"]').attributes('aria-label')).toBe('Descendre « Three »')
  })
})
