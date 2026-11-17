import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchHealth } from './api/health'
import { mountApp } from './testing/mountApp'

vi.mock('./api/health', () => ({
  fetchHealth: vi.fn(),
}))

describe('App', () => {
  beforeEach(() => {
    vi.mocked(fetchHealth).mockReset()
  })

  it('renders the API status returned by the backend', async () => {
    vi.mocked(fetchHealth).mockResolvedValue({ status: 'ok', database: 'ok' })

    const { wrapper } = await mountApp()

    expect(fetchHealth).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="api-status"]').text()).toBe('disponible')
    expect(wrapper.get('[data-testid="database-status"]').text()).toBe('disponible')
  })

  // TASK 188: the footer is in French (« API ok / Database ok » before).
  it('labels the footer in French', async () => {
    vi.mocked(fetchHealth).mockResolvedValue({ status: 'ok', database: 'error' })

    const { wrapper } = await mountApp()

    const footer = wrapper.get('[data-testid="api-status"]').element.closest('dl')
    expect(footer).not.toBeNull()
    expect(footer!.textContent).toContain('Base de données')
    expect(footer!.textContent).not.toContain('Database')
    expect(wrapper.get('[data-testid="database-status"]').text()).toBe('indisponible')
  })

  it('renders "indisponible" when the backend cannot be reached', async () => {
    vi.mocked(fetchHealth).mockRejectedValue(new Error('Network error'))

    const { wrapper } = await mountApp()

    expect(wrapper.get('[data-testid="api-status"]').text()).toBe('indisponible')
  })
})
