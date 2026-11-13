import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from './testing/mountApp'
import { ACTIVE_EMAIL, PASSWORD, installAuthBackend } from './testing/fakeAuthBackend'
import { emptyTaskFilters, sessionViewFilters } from './api/taskFilters'

/**
 * TASK 149: logout and loss of session.
 *
 * Contract used by these tests:
 * - The header of App.vue shows a button logout-button (« Se déconnecter ») while a developer is
 *   connected. A click sends POST /api/logout, empties the client state (developer, selected team,
 *   filter state of the views) and shows the login screen at /login, without the navigation.
 * - Any /api call answering 401 while a session was open (account deactivated, password reset
 *   elsewhere...) resets the client state the same way, goes back to /login and shows the message
 *   session-expired (role="alert"): « Votre session a expiré ou votre compte a été désactivé ».
 *   The message disappears after a new login.
 * - The 401 of POST /api/login itself (wrong credentials) is not a loss of session.
 */

const SESSION_EXPIRED = 'Votre session a expiré ou votre compte a été désactivé'

function hasNavigation(wrapper: VueWrapper): boolean {
  return wrapper.find('nav[aria-label="Navigation principale"]').exists()
}

async function logIn(wrapper: VueWrapper, email: string, password: string): Promise<void> {
  await wrapper.get('[data-testid="login-email"]').setValue(email)
  await wrapper.get('[data-testid="login-password"]').setValue(password)
  await wrapper.get('[data-testid="login-form"]').trigger('submit')
  await flushPromises()
}

describe('déconnexion et perte de session (TASK 149)', () => {
  beforeEach(() => {
    localStorage.clear()
    sessionStorage.clear()
    sessionViewFilters.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    sessionViewFilters.clear()
  })

  it('un clic sur « Se déconnecter » appelle POST /api/logout, revient à la connexion et masque la navigation', async () => {
    const { calls } = installAuthBackend({ authenticated: true, selectedTeamId: 1 })
    const { wrapper, router } = await mountApp('/backlog')
    expect(hasNavigation(wrapper)).toBe(true)
    sessionViewFilters.set('backlog', { ...emptyTaskFilters(), projectIds: [3] })

    const button = wrapper.get('[data-testid="logout-button"]')
    expect(button.text()).toContain('Se déconnecter')
    await button.trigger('click')
    await flushPromises()

    expect(calls.some((call) => call.method === 'POST' && call.url === '/api/logout')).toBe(true)
    expect(router.currentRoute.value.path).toBe('/login')
    expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(true)
    expect(hasNavigation(wrapper)).toBe(false)
    expect(wrapper.find('[data-testid="logout-button"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="team-switcher"]').exists()).toBe(false)
    expect(sessionViewFilters.get('backlog')).toEqual(emptyTaskFilters())
    // A voluntary logout is not a lost session.
    expect(wrapper.find('[data-testid="session-expired"]').exists()).toBe(false)
  })

  it('quand une vue reçoit un 401, l\'application revient à la connexion et affiche le message', async () => {
    const { backend } = installAuthBackend({ authenticated: true })
    const { wrapper, router } = await mountApp('/backlog')
    expect(hasNavigation(wrapper)).toBe(true)

    // The account is deactivated on the server: the session is no longer valid.
    backend.authenticated = false
    await router.push('/projects')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/login')
    expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(true)
    expect(hasNavigation(wrapper)).toBe(false)
    expect(wrapper.text()).not.toContain('Authentication required.')
    const message = wrapper.get('[data-testid="session-expired"]')
    expect(message.attributes('role')).toBe('alert')
    expect(message.text()).toContain(SESSION_EXPIRED)

    // Logging in again brings the shell back and drops the message.
    await logIn(wrapper, ACTIVE_EMAIL, PASSWORD)
    expect(hasNavigation(wrapper)).toBe(true)
    expect(wrapper.find('[data-testid="session-expired"]').exists()).toBe(false)
  })

  it('le 401 de POST /api/login n\'est pas traité comme une perte de session', async () => {
    installAuthBackend({ authenticated: false })
    const { wrapper, router } = await mountApp('/login')

    await logIn(wrapper, ACTIVE_EMAIL, 'wrong password')

    expect(router.currentRoute.value.path).toBe('/login')
    expect(wrapper.find('[data-testid="login-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="session-expired"]').exists()).toBe(false)
  })

  it('l\'anonyme qui ouvre l\'application ne voit pas le message de session expirée', async () => {
    installAuthBackend({ authenticated: false })
    const { wrapper } = await mountApp('/backlog')

    expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="session-expired"]').exists()).toBe(false)
  })
})
