import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installDevelopersBackend } from '../testing/fakeDevelopersBackend'

/**
 * TASK 081: liste des développeurs (/developers) — désactivation et réactivation des comptes.
 *
 * API (see testing/fakeDevelopersBackend.ts and tests/Functional/Deactivation/*):
 * - GET /api/developers -> every developer (deactivated included) {id, email, name, avatar, active};
 * - POST /api/developers/{id}/deactivate | reactivate -> 200 {id, email, name, avatar, active};
 *   409 {"error"} when deactivating oneself, 404 {"error"} for an unknown developer;
 * - GET /api/developers/assignable -> active developers only (candidates of new assignments).
 *
 * DOM contract:
 * - navigation item `nav-developers` (link to /developers, label « Développeurs »);
 * - inside data-testid="view-developers": one `developer-row` per developer (attribute
 *   data-developer-id) with `developer-name`, `developer-avatar` (<img>, only when the developer
 *   has an avatar), `developer-status` (« Actif » or « Désactivé »);
 * - an active developer other than the current one has a button `developer-deactivate`; it opens
 *   the confirmation dialog of ConfirmedAction (`confirm-dialog`, `confirm-dialog-consequence`,
 *   `confirm-dialog-confirm`, `confirm-dialog-cancel`) listing the consequences: sessions
 *   invalidated, MCP token invalidated, assignments and approvals kept. Only the confirmation
 *   sends POST .../deactivate;
 * - the current developer has no `developer-deactivate` button (self-deactivation is refused);
 * - a deactivated developer has a button `developer-reactivate` (POST .../reactivate; a
 *   confirmation step is allowed but not required);
 * - API errors are shown in an element with role="alert" containing the "error" message.
 */

function row(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return (wrapper.get(`[data-testid="developer-row"][data-developer-id="${id}"]`)) as DOMWrapper<Element>
}

async function openDevelopers() {
  const mounted = await mountApp('/developers')
  await flushPromises()
  return mounted
}

async function clickAndConfirmIfAsked(wrapper: VueWrapper, button: Omit<DOMWrapper<Element>, 'exists'>): Promise<void> {
  await button.trigger('click')
  await flushPromises()
  const confirm = wrapper.find('[data-testid="confirm-dialog-confirm"]')
  if (confirm.exists()) {
    await confirm.trigger('click')
    await flushPromises()
  }
}

describe('Developer list', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('is reachable from the navigation', async () => {
    installDevelopersBackend()
    const { wrapper, router } = await mountApp('/backlog')

    const item = wrapper.get('[data-testid="nav-developers"]')
    expect(item.text()).toBe('Développeurs')
    expect(item.attributes('href')).toBe('/developers')

    await item.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/developers')
    expect(wrapper.find('[data-testid="view-developers"]').exists()).toBe(true)
  })

  it('lists every developer with their avatar and account state', async () => {
    const { calls } = installDevelopersBackend()
    const { wrapper } = await openDevelopers()

    expect(calls.some((call) => call.method === 'GET' && call.url.split('?')[0] === '/api/developers')).toBe(true)
    const ids = wrapper.findAll('[data-testid="developer-row"]').map((element) => element.attributes('data-developer-id'))
    expect(ids).toEqual(['2', '1', '3', '4'])

    expect(row(wrapper, 2).get('[data-testid="developer-name"]').text()).toBe('Alice')
    expect(row(wrapper, 2).get('[data-testid="developer-avatar"]').attributes('src')).toBe('/api/developers/2/avatar?v=1')
    expect(row(wrapper, 3).find('[data-testid="developer-avatar"]').exists()).toBe(false)
    expect(row(wrapper, 2).get('[data-testid="developer-status"]').text()).toBe('Actif')
    expect(row(wrapper, 4).get('[data-testid="developer-status"]').text()).toBe('Désactivé')
  })

  it('offers deactivation for other active developers and reactivation for deactivated ones', async () => {
    installDevelopersBackend()
    const { wrapper } = await openDevelopers()

    expect(row(wrapper, 2).find('[data-testid="developer-deactivate"]').exists()).toBe(true)
    expect(row(wrapper, 2).find('[data-testid="developer-reactivate"]').exists()).toBe(false)
    expect(row(wrapper, 4).find('[data-testid="developer-deactivate"]').exists()).toBe(false)
    expect(row(wrapper, 4).find('[data-testid="developer-reactivate"]').exists()).toBe(true)
  })

  it('does not offer the current developer to deactivate themselves', async () => {
    installDevelopersBackend()
    const { wrapper } = await openDevelopers()

    expect(row(wrapper, 1).find('[data-testid="developer-deactivate"]').exists()).toBe(false)
  })

  describe('deactivation', () => {
    it('asks for a confirmation explaining the consequences, without calling the API', async () => {
      const { calls } = installDevelopersBackend()
      const { wrapper } = await openDevelopers()

      await row(wrapper, 2).get('[data-testid="developer-deactivate"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)
      const consequences = wrapper.findAll('[data-testid="confirm-dialog-consequence"]').map((item) => item.text()).join('\n')
      expect(consequences).toMatch(/session/i)
      expect(consequences).toMatch(/jeton MCP/i)
      expect(consequences).toMatch(/assignation/i)
      expect(consequences).toMatch(/approval/i)
      expect(calls.some((call) => call.url.endsWith('/deactivate'))).toBe(false)
    })

    it('cancelling deactivates nothing', async () => {
      const { backend, calls } = installDevelopersBackend()
      const { wrapper } = await openDevelopers()

      await row(wrapper, 2).get('[data-testid="developer-deactivate"]').trigger('click')
      await wrapper.get('[data-testid="confirm-dialog-cancel"]').trigger('click')
      await flushPromises()

      expect(calls.some((call) => call.url.endsWith('/deactivate'))).toBe(false)
      expect(backend.developers.find((developer) => developer.id === 2)!.active).toBe(true)
      expect(row(wrapper, 2).get('[data-testid="developer-status"]').text()).toBe('Actif')
    })

    it('deactivates the account once confirmed', async () => {
      const { backend, calls } = installDevelopersBackend()
      const { wrapper } = await openDevelopers()

      await row(wrapper, 2).get('[data-testid="developer-deactivate"]').trigger('click')
      await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
      await flushPromises()

      const posts = calls.filter((call) => call.method === 'POST' && call.url === '/api/developers/2/deactivate')
      expect(posts).toHaveLength(1)
      expect(backend.developers.find((developer) => developer.id === 2)!.active).toBe(false)
      expect(row(wrapper, 2).get('[data-testid="developer-status"]').text()).toBe('Désactivé')
      expect(row(wrapper, 2).find('[data-testid="developer-deactivate"]').exists()).toBe(false)
      expect(row(wrapper, 2).find('[data-testid="developer-reactivate"]').exists()).toBe(true)
    })

    it('shows the API error', async () => {
      const { backend } = installDevelopersBackend()
      const { wrapper } = await openDevelopers()

      await row(wrapper, 2).get('[data-testid="developer-deactivate"]').trigger('click')
      backend.developers = backend.developers.filter((developer) => developer.id !== 2)
      await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
      await flushPromises()

      const alerts = wrapper.findAll('[role="alert"]').map((alert) => alert.text()).join('\n')
      expect(alerts).toContain('Developer not found.')
    })
  })

  describe('reactivation', () => {
    it('reactivates a deactivated account', async () => {
      const { backend, calls } = installDevelopersBackend()
      const { wrapper } = await openDevelopers()

      await clickAndConfirmIfAsked(wrapper, row(wrapper, 4).get('[data-testid="developer-reactivate"]'))

      const posts = calls.filter((call) => call.method === 'POST' && call.url === '/api/developers/4/reactivate')
      expect(posts).toHaveLength(1)
      expect(backend.developers.find((developer) => developer.id === 4)!.active).toBe(true)
      expect(row(wrapper, 4).get('[data-testid="developer-status"]').text()).toBe('Actif')
      expect(row(wrapper, 4).find('[data-testid="developer-reactivate"]').exists()).toBe(false)
      expect(row(wrapper, 4).find('[data-testid="developer-deactivate"]').exists()).toBe(true)
    })
  })

  describe('assignment candidates', () => {
    async function candidateIds(wrapper: VueWrapper, router: Awaited<ReturnType<typeof mountApp>>['router']): Promise<string[]> {
      await router.push('/teams')
      await flushPromises()
      const alpha = wrapper.findAll('[data-testid="team-row"]').find((element) => element.attributes('data-team-id') === '1')!
      await alpha.get('[data-testid="team-open"]').trigger('click')
      await flushPromises()
      return wrapper
        .findAll('[data-testid="team-member-candidates"] option')
        .map((option) => option.attributes('value') ?? '')
        .filter((value) => value !== '')
    }

    it('a deactivated account is no longer offered for new assignments, a reactivated one is again', async () => {
      installDevelopersBackend()
      const { wrapper, router } = await openDevelopers()

      expect(await candidateIds(wrapper, router)).toEqual(['2', '3'])

      await router.push('/developers')
      await flushPromises()
      await row(wrapper, 2).get('[data-testid="developer-deactivate"]').trigger('click')
      await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
      await flushPromises()

      expect(await candidateIds(wrapper, router)).toEqual(['3'])

      await router.push('/developers')
      await flushPromises()
      await clickAndConfirmIfAsked(wrapper, row(wrapper, 4).get('[data-testid="developer-reactivate"]'))

      expect(await candidateIds(wrapper, router)).toEqual(['3', '4'])
    })
  })
})
