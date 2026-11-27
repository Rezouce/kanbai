import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ConfirmedAction from './ConfirmedAction.vue'

/**
 * TASK 071: ConfirmedAction.vue wraps one sensitive operation.
 *
 * - Props: triggerLabel, title, consequences (string[], shown as plain text), confirmLabel and
 *   action (() => Promise<unknown> | unknown), the API call of the operation.
 * - [data-testid="confirmed-action-trigger"] opens the prompt. Opening calls nothing.
 * - The prompt is [data-testid="confirm-dialog"] (role="dialog"): its title, and one
 *   [data-testid="confirm-dialog-consequence"] per consequence, in order.
 * - [data-testid="confirm-dialog-cancel"] closes the prompt. action is never called.
 * - [data-testid="confirm-dialog-confirm"] calls action exactly once. While it is pending the
 *   button is disabled. The prompt closes when action resolves.
 * - When action rejects, [data-testid="confirmed-action-error"] shows its message, explicitly.
 * - With triggerIcon, the trigger shows that icon; the label stays as visually hidden text (its
 *   accessible name) and as its title. triggerClass adds classes to the trigger.
 */

const consequences = [
  'La tâche « Login page » sera supprimée définitivement.',
  'Ses commentaires et pièces jointes seront supprimés.',
]

const mountAction = (action: () => unknown) =>
  mount(ConfirmedAction, {
    props: {
      triggerLabel: 'Supprimer',
      title: 'Supprimer la tâche ?',
      consequences,
      confirmLabel: 'Supprimer définitivement',
      action,
    },
  })

describe('ConfirmedAction', () => {
  it('calls nothing when the trigger is clicked, it only opens the prompt', async () => {
    const action = vi.fn()
    const wrapper = mountAction(action)

    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)

    await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')

    expect(wrapper.get('[data-testid="confirm-dialog"]').attributes('role')).toBe('dialog')
    expect(action).not.toHaveBeenCalled()
  })

  it('shows the title and every consequence before anything is confirmed', async () => {
    const wrapper = mountAction(vi.fn())

    await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')

    const dialog = wrapper.get('[data-testid="confirm-dialog"]')
    expect(dialog.text()).toContain('Supprimer la tâche ?')
    const items = wrapper.findAll('[data-testid="confirm-dialog-consequence"]')
    expect(items.map((item) => item.text())).toEqual(consequences)
  })

  it('cancelling closes the prompt and calls nothing', async () => {
    const action = vi.fn()
    const wrapper = mountAction(action)
    await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')

    await wrapper.get('[data-testid="confirm-dialog-cancel"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(action).not.toHaveBeenCalled()
  })

  it('calls the action exactly once when confirmed, then closes the prompt', async () => {
    const action = vi.fn().mockResolvedValue(undefined)
    const wrapper = mountAction(action)
    await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()

    expect(action).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="confirmed-action-error"]').exists()).toBe(false)
  })

  it('does not call the action twice while the first call is pending', async () => {
    let resolve: () => void = () => {}
    const action = vi.fn(() => new Promise<void>((done) => { resolve = done }))
    const wrapper = mountAction(action)
    await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    expect(wrapper.get('[data-testid="confirm-dialog-confirm"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')

    expect(action).toHaveBeenCalledTimes(1)
    resolve()
    await flushPromises()
  })

  it('shows the error explicitly when the action fails', async () => {
    const action = vi.fn().mockRejectedValue(new Error('Task is in an active sprint.'))
    const wrapper = mountAction(action)
    await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()

    expect(action).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toContain('Task is in an active sprint.')
  })

  it('shows an icon trigger that keeps the label as accessible name and tooltip', async () => {
    const wrapper = mount(ConfirmedAction, {
      props: {
        triggerLabel: 'Supprimer',
        triggerIcon: 'trash',
        triggerClass: 'icon-btn icon-btn--danger',
        title: 'Supprimer la tâche ?',
        consequences,
        confirmLabel: 'Supprimer définitivement',
        action: vi.fn(),
      },
    })

    const trigger = wrapper.get('[data-testid="confirmed-action-trigger"]')
    expect(trigger.find('svg').exists()).toBe(true)
    expect(trigger.get('.visually-hidden').text()).toBe('Supprimer')
    expect(trigger.attributes('title')).toBe('Supprimer')
    expect(trigger.classes()).toEqual(expect.arrayContaining(['icon-btn', 'icon-btn--danger']))

    await trigger.trigger('click')
    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)
  })

  it('shows the label as text and no tooltip without triggerIcon', () => {
    const trigger = mountAction(vi.fn()).get('[data-testid="confirmed-action-trigger"]')

    expect(trigger.text()).toBe('Supprimer')
    expect(trigger.find('svg').exists()).toBe(false)
    expect(trigger.attributes('title')).toBeUndefined()
  })
})
