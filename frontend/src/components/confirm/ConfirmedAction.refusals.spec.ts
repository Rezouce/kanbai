import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ConfirmedAction from './ConfirmedAction.vue'
import { ApiError } from '../../api/http'

/**
 * TASK 199: a refusal of the API carrying a known `code` is shown in French (apiErrorLabel, without
 * a task title: ConfirmedAction does not know it). An error already translated by the caller (a
 * plain Error, e.g. BacklogView, TASK 188) is shown as is: never translated twice. An unknown code
 * keeps the server message.
 */

async function confirmWith(action: () => unknown) {
  const wrapper = mount(ConfirmedAction, {
    props: { triggerLabel: 'Bloquer', title: 'Bloquer cette tâche ?', consequences: [], confirmLabel: 'Bloquer', action },
  })
  await wrapper.get('[data-testid="confirmed-action-trigger"]').trigger('click')
  await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
  await flushPromises()
  return wrapper
}

describe('ConfirmedAction: translated refusals (TASK 199)', () => {
  it('shows a task_archived refusal in French', async () => {
    const wrapper = await confirmWith(() => Promise.reject(new ApiError('Task "Login page" is archived: it is read only.', 409, 'task_archived')))

    expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toBe('La tâche est archivée : elle est en lecture seule.')
  })

  it('keeps the message of an error already translated by the caller', async () => {
    const translated = 'La tâche « Login page » est archivée : elle est en lecture seule.'
    const wrapper = await confirmWith(() => Promise.reject(new Error(translated)))

    expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toBe(translated)
  })

  it('keeps the server message for an unknown code', async () => {
    const wrapper = await confirmWith(() => Promise.reject(new ApiError('Server says no.', 409, 'some_future_code')))

    expect(wrapper.get('[data-testid="confirmed-action-error"]').text()).toBe('Server says no.')
  })
})
