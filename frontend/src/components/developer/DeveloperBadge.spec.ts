import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import DeveloperBadge from './DeveloperBadge.vue'

/**
 * TASK 151: DeveloperBadge.vue, the avatar and the name of a developer, used wherever a developer is
 * shown (histories included).
 *
 * - Prop: developer ({ name, avatar: string | null }, the DeveloperSummary of the API).
 * - [data-testid="developer-badge"]: the root element.
 * - [data-testid="developer-badge-avatar"]: an <img> whose src is exactly the avatar URL given by the
 *   API (versioned with ?v=, never rewritten nor cached by the client), only when there is an avatar.
 * - [data-testid="developer-badge-initials"]: the initials (first letter of the first two words,
 *   upper case), only when there is no avatar.
 * - [data-testid="developer-badge-name"]: the name.
 */

describe('DeveloperBadge (TASK 151)', () => {
  it('shows the avatar and the name', () => {
    const wrapper = mount(DeveloperBadge, {
      props: { developer: { id: 1, name: 'Alice Martin', avatar: '/api/developers/1/avatar?v=3' } },
    })

    const img = wrapper.get('[data-testid="developer-badge-avatar"]')
    expect(img.element.tagName).toBe('IMG')
    expect(img.attributes('src')).toBe('/api/developers/1/avatar?v=3')
    expect(wrapper.get('[data-testid="developer-badge-name"]').text()).toBe('Alice Martin')
    expect(wrapper.find('[data-testid="developer-badge-initials"]').exists()).toBe(false)
  })

  it('shows the initials instead of the avatar when there is none', () => {
    const wrapper = mount(DeveloperBadge, { props: { developer: { id: 1, name: 'alice martin', avatar: null } } })

    expect(wrapper.find('[data-testid="developer-badge-avatar"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="developer-badge-initials"]').text()).toBe('AM')
    expect(wrapper.get('[data-testid="developer-badge-name"]').text()).toBe('alice martin')
  })

  it('shows a single initial for a one-word name', () => {
    const wrapper = mount(DeveloperBadge, { props: { developer: { id: 2, name: 'Bob', avatar: null } } })

    expect(wrapper.get('[data-testid="developer-badge-initials"]').text()).toBe('B')
  })

  it('shows the new image when the API gives a new versioned URL', async () => {
    const wrapper = mount(DeveloperBadge, {
      props: { developer: { id: 1, name: 'Alice', avatar: '/api/developers/1/avatar?v=1' } },
    })

    await wrapper.setProps({ developer: { id: 1, name: 'Alice', avatar: '/api/developers/1/avatar?v=2' } })

    expect(wrapper.get('[data-testid="developer-badge-avatar"]').attributes('src')).toBe('/api/developers/1/avatar?v=2')
  })
})
