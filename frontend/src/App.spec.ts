import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import App from './App.vue'
import { fetchHealth } from './api/health'

vi.mock('./api/health', () => ({
  fetchHealth: vi.fn(),
}))

describe('App', () => {
  beforeEach(() => {
    vi.mocked(fetchHealth).mockReset()
  })

  it('renders the API status returned by the backend', async () => {
    vi.mocked(fetchHealth).mockResolvedValue({ status: 'ok', database: 'ok' })

    const wrapper = mount(App)
    await flushPromises()

    expect(fetchHealth).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="api-status"]').text()).toBe('ok')
    expect(wrapper.get('[data-testid="database-status"]').text()).toBe('ok')
  })

  it('renders "error" when the backend cannot be reached', async () => {
    vi.mocked(fetchHealth).mockRejectedValue(new Error('Network error'))

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.get('[data-testid="api-status"]').text()).toBe('error')
  })
})
