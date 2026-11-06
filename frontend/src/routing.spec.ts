import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { createAppRouter } from './router'
import { mountApp } from './testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from './testing/fakeAccountBackend'

/**
 * TASK 079: routage SPA, navigation principale et shell.
 *
 * Contract used by these tests:
 * - `src/router.ts` (or `src/router/index.ts`) exports `createAppRouter(history?)`; without
 *   argument it uses the browser history at the site root (URLs are /backlog, not /build/backlog);
 *   main.ts installs it: `createApp(App).use(createAppRouter()).mount('#app')`.
 * - One route per section, each with its own view component:
 *   /backlog, /kanban, /sprints/closed, /teams, /projects, /types, /account; `/` redirects to /backlog.
 * - Navigation items are links (`<a href>`, e.g. RouterLink) with data-testid nav-<key>
 *   and aria-current="page" on the active one only.
 * - The view of each section renders data-testid="view-<key>" and the shell (or the view) a
 *   section-title heading with the section label; nothing of a section is shown without session.
 * - team-switcher / selected-team stay in the shell, on every section (TASK 069 contract).
 */

const SECTIONS = [
  { key: 'backlog', label: 'Backlog', path: '/backlog' },
  { key: 'kanban', label: 'Kanban', path: '/kanban' },
  { key: 'closed-sprints', label: 'Sprints clôturés', path: '/sprints/closed' },
  { key: 'teams', label: 'Équipes', path: '/teams' },
  { key: 'projects', label: 'Projets', path: '/projects' },
  { key: 'task-types', label: 'Types', path: '/types' },
  { key: 'account', label: 'Paramètres du compte', path: '/account' },
] as const

describe('routage SPA (TASK 079)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('routes', () => {
    it('gives every section its own URL and its own view', () => {
      const router = createAppRouter()

      const components = SECTIONS.map(({ path }) => {
        const resolved = router.resolve(path)
        expect(resolved.matched.length, path).toBeGreaterThan(0)
        expect(resolved.path, path).toBe(path)
        const component = resolved.matched[resolved.matched.length - 1].components?.default
        expect(component, path).toBeDefined()
        return component
      })

      expect(new Set(components).size).toBe(SECTIONS.length)
    })

    it('opens the backlog at the root URL', async () => {
      installAccountBackend()

      const { router, wrapper } = await mountApp('/')

      expect(router.currentRoute.value.path).toBe('/backlog')
      expect(wrapper.get('[data-testid="nav-backlog"]').attributes('aria-current')).toBe('page')
    })

    it('uses the browser URL at the site root, not under the assets base', async () => {
      const router = createAppRouter()

      await router.push('/kanban')

      expect(window.location.pathname).toBe('/kanban')
    })
  })

  describe('navigation', () => {
    it('renders each navigation item as a keyboard-reachable link to the section URL', async () => {
      installAccountBackend()

      const { wrapper } = await mountApp('/backlog')

      for (const { key, path } of SECTIONS) {
        const item = wrapper.get(`[data-testid="nav-${key}"]`)
        expect(item.element.tagName, key).toBe('A')
        expect(item.attributes('href'), key).toBe(path)
        expect(item.attributes('tabindex'), key).not.toBe('-1')
      }
    })

    it.each(SECTIONS)('navigates to "$label" ($path) from the navigation', async ({ key, label, path }) => {
      installAccountBackend()
      const { router, wrapper } = await mountApp(key === 'backlog' ? '/account' : '/backlog')

      await wrapper.get(`[data-testid="nav-${key}"]`).trigger('click')
      await flushPromises()

      expect(router.currentRoute.value.path).toBe(path)
      expect(wrapper.get(`[data-testid="nav-${key}"]`).attributes('aria-current')).toBe('page')
      expect(wrapper.get('[data-testid="section-title"]').text()).toContain(label)
      expect(wrapper.find(`[data-testid="view-${key}"]`).exists()).toBe(true)
    })

    it('marks only the active section with aria-current', async () => {
      installAccountBackend()

      const { wrapper } = await mountApp('/projects')

      const current = SECTIONS.filter(
        ({ key }) => wrapper.get(`[data-testid="nav-${key}"]`).attributes('aria-current') === 'page',
      ).map(({ key }) => key)
      expect(current).toEqual(['projects'])
    })
  })

  describe('rechargement d\'une URL de section', () => {
    it.each(SECTIONS)('restores the "$label" view when $path is reloaded', async ({ key, label, path }) => {
      installAccountBackend({ selectedTeamId: ALPHA.id })

      const { router, wrapper } = await mountApp(path)

      expect(router.currentRoute.value.path).toBe(path)
      expect(wrapper.get(`[data-testid="nav-${key}"]`).attributes('aria-current')).toBe('page')
      expect(wrapper.get('[data-testid="section-title"]').text()).toContain(label)
      expect(wrapper.find(`[data-testid="view-${key}"]`).exists()).toBe(true)
      for (const other of SECTIONS.filter((section) => section.key !== key)) {
        expect(wrapper.find(`[data-testid="view-${other.key}"]`).exists(), other.key).toBe(false)
      }
    })

    it.each(SECTIONS)('lets any active developer without a selected team open $path', async ({ key, path }) => {
      installAccountBackend({ selectedTeamId: null, teams: [] })

      const { wrapper } = await mountApp(path)

      expect(wrapper.find(`[data-testid="view-${key}"]`).exists()).toBe(true)
    })

    it('shows no section content without an authenticated session', async () => {
      installAccountBackend({ authenticated: false })

      const { wrapper } = await mountApp('/kanban')

      expect(wrapper.find('[data-testid="section-title"]').exists()).toBe(false)
      for (const { key } of SECTIONS) {
        expect(wrapper.find(`[data-testid="view-${key}"]`).exists(), key).toBe(false)
        expect(wrapper.find(`[data-testid="nav-${key}"]`).exists(), key).toBe(false)
      }
    })
  })

  describe('équipe sélectionnée dans le shell', () => {
    it.each(SECTIONS)('keeps the team switcher visible on $path', async ({ path }) => {
      installAccountBackend({ selectedTeamId: BETA.id })

      const { wrapper } = await mountApp(path)

      expect(wrapper.find('[data-testid="team-switcher"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    })

    it('keeps the selected team when moving between sections', async () => {
      installAccountBackend({ selectedTeamId: ALPHA.id })
      const { wrapper } = await mountApp('/backlog')

      await wrapper.get('[data-testid="nav-kanban"]').trigger('click')
      await flushPromises()

      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(ALPHA.name)
    })

    it('changes the team from a section without leaving it, and stores it on the server', async () => {
      const { backend, calls } = installAccountBackend({ selectedTeamId: ALPHA.id })
      const { router, wrapper } = await mountApp('/kanban')

      await wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
      await flushPromises()

      const put = calls.find((call) => call.method === 'PUT' && call.url === '/api/me/selected-team')
      expect(put?.body).toEqual({ teamId: BETA.id })
      expect(backend.selectedTeamId).toBe(BETA.id)
      expect(router.currentRoute.value.path).toBe('/kanban')
      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    })

    it('restores the team chosen in a previous connection', async () => {
      const { backend } = installAccountBackend({ selectedTeamId: ALPHA.id })
      const first = await mountApp('/backlog')
      await first.wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
      await flushPromises()
      first.wrapper.unmount()

      // New connection: same server state, nothing kept in the browser.
      localStorage.clear()
      sessionStorage.clear()
      installAccountBackend({ selectedTeamId: backend.selectedTeamId })
      const { wrapper } = await mountApp('/backlog')

      expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
      expect((wrapper.get('[data-testid="team-switcher"]').element as HTMLSelectElement).value).toBe(String(BETA.id))
    })
  })
})
