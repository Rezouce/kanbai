import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintPreparation from './SprintPreparation.vue'

/**
 * TASK 046, reworked by TASK 175: SprintPreparation.vue, the preparation step of the sprint start
 * (after the task selection). The rule of the planned story points (App\Domain\Sprint\PlannedStoryPoints)
 * is applied by the server only: the component shows the results of the last
 * POST /api/teams/{id}/sprint-preparation response and computes no violation nor total.
 *
 * - Props: items (the selected tasks, in order, from the response: { id, title,
 *   estimatedStoryPoints, plannedStoryPoints, violation: 'negative' | 'missing' |
 *   'exceeds_estimate' | null }), total (the response's totalPlannedStoryPoints), capacity
 *   (optional, see SprintPreparation.serverCapacity.spec.ts), checking (optional boolean: a newer
 *   server check is pending).
 * - Each task is a row [data-testid="sprint-prep-<id>"] showing its title and its estimate in
 *   [data-testid="estimated-<id>"]; the planned value is the number input
 *   [data-testid="planned-<id>"] (an empty input = null), prefilled at mount with the item's
 *   plannedStoryPoints (the server already merged the values entered before); later items given by
 *   the parent do not overwrite what is being typed.
 * - An item whose violation is not null shows [data-testid="planned-error-<id>"] with
 *   data-violation="<violation>" and its French message, whatever the value typed.
 * - [data-testid="sprint-planned-total"] shows the total prop.
 * - [data-testid="sprint-preparation-continue"] is disabled while an item has a violation or while
 *   checking is true; clicking it emits continue with the current values (Record).
 * - [data-testid="sprint-preparation-back"] emits back with the current values (Record); every
 *   input emits change with them (for the parent to ask the server again).
 */

type Violation = 'negative' | 'missing' | 'exceeds_estimate' | null

const item = (id: number, title: string, estimated: number | null, planned: number | null, violation: Violation = null) => ({
  id,
  title,
  estimatedStoryPoints: estimated,
  plannedStoryPoints: planned,
  violation,
})

const items = [item(1, 'One', 3, 3), item(2, 'Two', 2.5, 2.5), item(3, 'Three', null, null)]

const input = (wrapper: ReturnType<typeof mount>, id: number) =>
  wrapper.get(`[data-testid="planned-${id}"]`).element as HTMLInputElement

const continueButton = (wrapper: ReturnType<typeof mount>) => wrapper.get('[data-testid="sprint-preparation-continue"]')

describe('SprintPreparation', () => {
  it('lists each selected task with its estimate', () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })

    expect(wrapper.findAll('[data-testid^="sprint-prep-"]')).toHaveLength(3)
    expect(wrapper.get('[data-testid="sprint-prep-1"]').text()).toContain('One')
    expect(wrapper.get('[data-testid="estimated-2"]').text()).toContain('2.5')
  })

  it('prefills the planned values given by the server and shows its total', () => {
    const wrapper = mount(SprintPreparation, { props: { items: [item(1, 'One', 3, 2), items[1], items[2]], total: 4.5 } })

    expect(input(wrapper, 1).value).toBe('2')
    expect(input(wrapper, 2).value).toBe('2.5')
    expect(input(wrapper, 3).value).toBe('')
    expect(wrapper.get('[data-testid="sprint-planned-total"]').text()).toContain('4.5')
    expect(wrapper.find('[data-testid^="planned-error-"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('shows the total of the server, never a local sum', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })

    await wrapper.get('[data-testid="planned-1"]').setValue('1.5')
    // Not recomputed (1.5 + 2.5 = 4): the parent passes the new total of the server.
    expect(wrapper.get('[data-testid="sprint-planned-total"]').text()).toContain('5.5')

    await wrapper.setProps({ total: 42 })
    expect(wrapper.get('[data-testid="sprint-planned-total"]').text()).toContain('42')
  })

  it('shows the violations of the server, where no local rule would refuse the value', () => {
    // 2 planned for an estimate of 3: valid for the local rule of old, refused by the server.
    const wrapper = mount(SprintPreparation, {
      props: { items: [item(1, 'One', 3, 2, 'exceeds_estimate'), item(2, 'Two', 2.5, -1, 'negative'), item(3, 'Three', null, null, 'missing')], total: 1 },
    })

    expect(wrapper.get('[data-testid="planned-error-1"]').attributes('data-violation')).toBe('exceeds_estimate')
    expect(wrapper.get('[data-testid="planned-error-1"]').text()).toContain("Ne doit pas dépasser l'estimation.")
    expect(wrapper.get('[data-testid="planned-error-2"]').attributes('data-violation')).toBe('negative')
    expect(wrapper.get('[data-testid="planned-error-3"]').attributes('data-violation')).toBe('missing')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('refuses nothing the server accepts, even a value above the estimate', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })

    await wrapper.get('[data-testid="planned-1"]').setValue('30')
    await wrapper.get('[data-testid="planned-2"]').setValue('-4')

    expect(wrapper.find('[data-testid^="planned-error-"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('follows the violations given by the parent without resetting the inputs', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })
    await wrapper.get('[data-testid="planned-1"]').setValue('9')

    await wrapper.setProps({ items: [item(1, 'One', 3, 9, 'exceeds_estimate'), items[1], items[2]], total: 11.5 })

    expect(input(wrapper, 1).value).toBe('9')
    expect(wrapper.get('[data-testid="planned-error-1"]').attributes('data-violation')).toBe('exceeds_estimate')
    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.setProps({ items, total: 5.5 })
    expect(wrapper.find('[data-testid="planned-error-1"]').exists()).toBe(false)
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('cannot continue while a server check is pending', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5, checking: true } })

    expect(continueButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.setProps({ checking: false })
    expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('emits change with the current values on each input', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })

    await wrapper.get('[data-testid="planned-2"]').setValue('1')
    await wrapper.get('[data-testid="planned-3"]').setValue('')

    expect(wrapper.emitted('change')).toEqual([[{ 1: 3, 2: 1, 3: null }], [{ 1: 3, 2: 1, 3: null }]])
  })

  it('emits continue with the current values', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })

    await wrapper.get('[data-testid="planned-2"]').setValue('1')
    await continueButton(wrapper).trigger('click')

    expect(wrapper.emitted('continue')).toEqual([[{ 1: 3, 2: 1, 3: null }]])
  })

  it('goes back to the selection with the entered values', async () => {
    const wrapper = mount(SprintPreparation, { props: { items, total: 5.5 } })

    await wrapper.get('[data-testid="planned-1"]').setValue('2')
    await wrapper.get('[data-testid="planned-2"]').setValue('')
    await wrapper.get('[data-testid="sprint-preparation-back"]').trigger('click')

    expect(wrapper.emitted('back')).toEqual([[{ 1: 2, 2: null, 3: null }]])
  })
})
