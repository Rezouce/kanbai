import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { createAppRouter } from './router'
import { mountApp } from './testing/mountApp'
import {
  ACCOUNT_DISABLED,
  ACTIVE_EMAIL,
  DEACTIVATED_EMAIL,
  INVALID_CREDENTIALS,
  INVITATION_TOKEN,
  INVITED_EMAIL,
  PASSWORD,
  REGISTERED_EMAIL,
  RESET_TOKEN,
  installAuthBackend,
} from './testing/fakeAuthBackend'

/**
 * TASK 080: login, invitation, account creation and password reset screens.
 *
 * Contract used by these tests (the pages are routes of the application router, mounted by App.vue):
 * - Public routes, usable without session and without the navigation:
 *   /login, /forgot-password, /reset-password/:token, /invitations/:token
 *   (the last two are the exact paths of the links emailed by the backend).
 *   Visiting a section without session shows the login form (inline or by redirecting to /login).
 * - /login: form login-form, inputs login-email and login-password, POST /api/login
 *   {"email","password"}. Error login-error (role="alert"), in French, the backend text is never shown as is (TASK 176:
 *   invalid credentials, deactivated account and login throttling are told apart). Link forgot-password-link
 *   to /forgot-password. After a successful login the shell (navigation) is shown, outside /login.
 * - /invite (navigation item nav-invite, view view-invite), for any connected developer: form
 *   invitation-form, input invitation-email-input, POST /api/invitations {"email"}; success message
 *   invitation-success naming the email; error invitation-error (409, 422). Inviting the same email
 *   again re-sends the invitation (the API invalidates the previous link).
 * - /invitations/:token: GET /api/invitations/{token}; the invited email is shown read-only in
 *   invitation-email; form account-creation-form with account-name and account-password (required),
 *   account-avatar (optional file input); POST multipart /api/invitations/{token}/accept (name,
 *   password, avatar). Success account-created: mentions the MCP token (available in the account
 *   settings once logged in) and links to /login (login-link). Invalid, used or invalidated link:
 *   invitation-invalid and no form. Validation error: account-creation-error.
 * - /forgot-password: form password-reset-request-form, input password-reset-email,
 *   POST /api/password-resets {"email"}; confirmation password-reset-confirmation, the same text
 *   whatever the email.
 * - /reset-password/:token: GET /api/password-resets/{token}; form new-password-form with input
 *   new-password, POST /api/password-resets/{token} {"password"}; success password-reset-success with
 *   login-link to /login; unknown or used link: password-reset-invalid and no form; validation
 *   error: password-reset-error.
 */

async function submit(wrapper: VueWrapper, form: string): Promise<void> {
  await wrapper.get(`[data-testid="${form}"]`).trigger('submit')
  await flushPromises()
}

function setFile(wrapper: VueWrapper, selector: string, file: File): Promise<void> {
  const input = wrapper.get(selector)
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  return input.trigger('change')
}

function readOnlyValue(wrapper: VueWrapper, testid: string): string {
  const element = wrapper.get(`[data-testid="${testid}"]`).element
  if (element instanceof HTMLInputElement) {
    expect(element.readOnly || element.disabled, `${testid} must be read-only`).toBe(true)
    return element.value
  }
  return element.textContent ?? ''
}

describe('écrans d\'authentification (TASK 080)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('routes', () => {
    it.each([
      ['/login'],
      ['/forgot-password'],
      ['/reset-password/' + RESET_TOKEN],
      ['/invitations/' + INVITATION_TOKEN],
      ['/invite'],
    ])('declares a page for %s', (path) => {
      const router = createAppRouter()

      const resolved = router.resolve(path)

      expect(resolved.matched.length, path).toBeGreaterThan(0)
      expect(resolved.path).toBe(path)
      expect(resolved.matched[resolved.matched.length - 1].components?.default, path).toBeDefined()
    })

    it('captures the token of the emailed links', () => {
      const router = createAppRouter()

      expect(router.resolve('/invitations/' + INVITATION_TOKEN).params.token).toBe(INVITATION_TOKEN)
      expect(router.resolve('/reset-password/' + RESET_TOKEN).params.token).toBe(RESET_TOKEN)
    })

    it('gives each authentication page its own view', () => {
      const router = createAppRouter()
      const component = (path: string) => {
        const matched = router.resolve(path).matched
        return matched[matched.length - 1]?.components?.default
      }

      const views = ['/login', '/forgot-password', '/reset-password/x', '/invitations/x', '/invite', '/backlog'].map(component)

      expect(new Set(views).size).toBe(views.length)
    })
  })

  describe('connexion', () => {
    it('shows the login form, without navigation, to an anonymous visitor', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/login')

      expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="login-password"]').attributes('type')).toBe('password')
    })

    it('asks an anonymous visitor of a section to log in', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/kanban')

      expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="view-kanban"]').exists()).toBe(false)
    })

    it('logs an active developer in and opens the application', async () => {
      const { backend, calls } = installAuthBackend()
      const { router, wrapper } = await mountApp('/login')

      await wrapper.get('[data-testid="login-email"]').setValue(ACTIVE_EMAIL)
      await wrapper.get('[data-testid="login-password"]').setValue(PASSWORD)
      await submit(wrapper, 'login-form')

      const login = calls.find((call) => call.method === 'POST' && call.url === '/api/login')
      expect(login?.body).toEqual({ email: ACTIVE_EMAIL, password: PASSWORD })
      expect(backend.authenticated).toBe(true)
      expect(router.currentRoute.value.path).not.toBe('/login')
      expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="section-title"]').exists()).toBe(true)
    })

    it('refuses a wrong password with a generic message', async () => {
      installAuthBackend()
      const { router, wrapper } = await mountApp('/login')

      await wrapper.get('[data-testid="login-email"]').setValue(ACTIVE_EMAIL)
      await wrapper.get('[data-testid="login-password"]').setValue('wrong password')
      await submit(wrapper, 'login-form')

      const error = wrapper.get('[data-testid="login-error"]')
      expect(error.attributes('role')).toBe('alert')
      expect(error.text()).not.toBe('')
      expect(router.currentRoute.value.path).toBe('/login')
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
    })

    it('refuses a deactivated account with its own message', async () => {
      installAuthBackend()
      const wrong = await mountApp('/login')
      await wrong.wrapper.get('[data-testid="login-email"]').setValue('nobody@example.com')
      await wrong.wrapper.get('[data-testid="login-password"]').setValue('whatever')
      await submit(wrong.wrapper, 'login-form')
      const genericMessage = wrong.wrapper.get('[data-testid="login-error"]').text()
      wrong.wrapper.unmount()

      installAuthBackend()
      const { wrapper } = await mountApp('/login')
      await wrapper.get('[data-testid="login-email"]').setValue(DEACTIVATED_EMAIL)
      await wrapper.get('[data-testid="login-password"]').setValue(PASSWORD)
      await submit(wrapper, 'login-form')

      const message = wrapper.get('[data-testid="login-error"]').text()
      expect(message).not.toBe('')
      expect(message).not.toBe(genericMessage)
      expect(message).not.toContain(ACCOUNT_DISABLED)
      expect(message).not.toContain(INVALID_CREDENTIALS)
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
    })

    it('links to the password reset request', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/login')

      expect(wrapper.get('[data-testid="forgot-password-link"]').attributes('href')).toBe('/forgot-password')
    })
  })

  describe('invitation depuis l\'interface', () => {
    it('is reachable from the navigation by any connected developer', async () => {
      installAuthBackend({ authenticated: true })

      const { wrapper } = await mountApp('/backlog')
      const item = wrapper.get('[data-testid="nav-invite"]')
      expect(item.attributes('href')).toBe('/invite')

      await item.trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="view-invite"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="invitation-form"]').exists()).toBe(true)
    })

    it('is not available without session', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/invite')

      expect(wrapper.find('[data-testid="invitation-form"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(true)
    })

    it('invites an email address and confirms it', async () => {
      const { backend, calls } = installAuthBackend({ authenticated: true })
      const { wrapper } = await mountApp('/invite')

      await wrapper.get('[data-testid="invitation-email-input"]').setValue('dave@example.com')
      await submit(wrapper, 'invitation-form')

      const post = calls.find((call) => call.method === 'POST' && call.url === '/api/invitations')
      expect(post?.body).toEqual({ email: 'dave@example.com' })
      expect(backend.sentInvitations).toEqual(['dave@example.com'])
      expect(wrapper.get('[data-testid="invitation-success"]').text()).toContain('dave@example.com')
      expect(wrapper.find('[data-testid="invitation-error"]').exists()).toBe(false)
    })

    it('re-sends the invitation of an email already invited', async () => {
      const { backend } = installAuthBackend({ authenticated: true })
      const { wrapper } = await mountApp('/invite')

      await wrapper.get('[data-testid="invitation-email-input"]').setValue('dave@example.com')
      await submit(wrapper, 'invitation-form')
      await wrapper.get('[data-testid="invitation-email-input"]').setValue('dave@example.com')
      await submit(wrapper, 'invitation-form')

      expect(backend.sentInvitations).toEqual(['dave@example.com', 'dave@example.com'])
      expect(wrapper.get('[data-testid="invitation-success"]').text()).toContain('dave@example.com')
    })

    it('explains why the email of an existing account cannot be invited', async () => {
      const { backend } = installAuthBackend({ authenticated: true })
      const { wrapper } = await mountApp('/invite')

      await wrapper.get('[data-testid="invitation-email-input"]').setValue(REGISTERED_EMAIL)
      await submit(wrapper, 'invitation-form')

      expect(backend.sentInvitations).toEqual([])
      expect(wrapper.get('[data-testid="invitation-error"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="invitation-success"]').exists()).toBe(false)
    })

    it('reports an invalid email', async () => {
      const { backend } = installAuthBackend({ authenticated: true })
      const { wrapper } = await mountApp('/invite')

      await wrapper.get('[data-testid="invitation-email-input"]').setValue('not-an-email')
      await submit(wrapper, 'invitation-form')

      expect(backend.sentInvitations).toEqual([])
      expect(wrapper.get('[data-testid="invitation-error"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="invitation-success"]').exists()).toBe(false)
    })
  })

  describe('création de compte depuis une invitation', () => {
    it('opens the account creation page of the emailed link, without session', async () => {
      const { calls } = installAuthBackend()

      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      expect(calls.some((call) => call.method === 'GET' && call.url === '/api/invitations/' + INVITATION_TOKEN)).toBe(true)
      expect(wrapper.find('[data-testid="account-creation-form"]').exists()).toBe(true)
      expect(readOnlyValue(wrapper, 'invitation-email')).toContain(INVITED_EMAIL)
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="login-form"]').exists()).toBe(false)
    })

    it('marks the name and the password as required, the avatar as optional', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      expect(wrapper.get('[data-testid="account-name"]').attributes('required')).toBeDefined()
      expect(wrapper.get('[data-testid="account-password"]').attributes('required')).toBeDefined()
      expect(wrapper.get('[data-testid="account-password"]').attributes('type')).toBe('password')
      const avatar = wrapper.get('[data-testid="account-avatar"]')
      expect(avatar.attributes('type')).toBe('file')
      expect(avatar.attributes('required')).toBeUndefined()
    })

    it('creates the account and points to the login and the MCP token', async () => {
      const { backend, calls } = installAuthBackend()
      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      await wrapper.get('[data-testid="account-name"]').setValue('Carol')
      await wrapper.get('[data-testid="account-password"]').setValue('Carol-password-2026!')
      await submit(wrapper, 'account-creation-form')

      const accept = calls.find((call) => call.method === 'POST' && call.url === `/api/invitations/${INVITATION_TOKEN}/accept`)
      expect(accept?.form).toBeInstanceOf(FormData)
      expect(accept?.form?.get('name')).toBe('Carol')
      expect(accept?.form?.get('password')).toBe('Carol-password-2026!')
      expect(backend.createdAccounts).toEqual([
        { email: INVITED_EMAIL, name: 'Carol', password: 'Carol-password-2026!', avatar: null },
      ])

      const created = wrapper.get('[data-testid="account-created"]')
      expect(created.text()).toContain('MCP')
      expect(wrapper.get('[data-testid="login-link"]').attributes('href')).toBe('/login')
      expect(wrapper.find('[data-testid="account-creation-form"]').exists()).toBe(false)
    })

    it('sends the optional avatar', async () => {
      const { backend } = installAuthBackend()
      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)
      const avatar = new File([new Uint8Array([137, 80, 78, 71])], 'carol.png', { type: 'image/png' })

      await wrapper.get('[data-testid="account-name"]').setValue('Carol')
      await wrapper.get('[data-testid="account-password"]').setValue('Carol-password-2026!')
      await setFile(wrapper, '[data-testid="account-avatar"]', avatar)
      await submit(wrapper, 'account-creation-form')

      expect(backend.createdAccounts).toHaveLength(1)
      expect(backend.createdAccounts[0].avatar?.name).toBe('carol.png')
      expect(wrapper.find('[data-testid="account-created"]').exists()).toBe(true)
    })

    it('does not create an account without a name', async () => {
      const { backend } = installAuthBackend()
      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      await wrapper.get('[data-testid="account-password"]').setValue('Carol-password-2026!')
      await submit(wrapper, 'account-creation-form')

      expect(backend.createdAccounts).toEqual([])
      expect(wrapper.get('[data-testid="account-creation-error"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="account-created"]').exists()).toBe(false)
    })

    it('does not create an account without a password', async () => {
      const { backend } = installAuthBackend()
      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      await wrapper.get('[data-testid="account-name"]').setValue('Carol')
      await submit(wrapper, 'account-creation-form')

      expect(backend.createdAccounts).toEqual([])
      expect(wrapper.get('[data-testid="account-creation-error"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="account-created"]').exists()).toBe(false)
    })

    it('refuses explicitly a link that is invalid or already used', async () => {
      installAuthBackend({ invitations: new Map() })

      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      expect(wrapper.get('[data-testid="invitation-invalid"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="account-creation-form"]').exists()).toBe(false)
    })

    it('refuses the link once the account is created', async () => {
      const { backend } = installAuthBackend()
      const first = await mountApp('/invitations/' + INVITATION_TOKEN)
      await first.wrapper.get('[data-testid="account-name"]').setValue('Carol')
      await first.wrapper.get('[data-testid="account-password"]').setValue('Carol-password-2026!')
      await submit(first.wrapper, 'account-creation-form')
      first.wrapper.unmount()
      expect(backend.invitations.size).toBe(0)

      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      expect(wrapper.find('[data-testid="invitation-invalid"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="account-creation-form"]').exists()).toBe(false)
    })

    it('refuses the link when it is invalidated while the page is open', async () => {
      const { backend } = installAuthBackend()
      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)
      backend.invitations.clear()

      await wrapper.get('[data-testid="account-name"]').setValue('Carol')
      await wrapper.get('[data-testid="account-password"]').setValue('Carol-password-2026!')
      await submit(wrapper, 'account-creation-form')

      expect(backend.createdAccounts).toEqual([])
      expect(wrapper.find('[data-testid="invitation-invalid"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="account-created"]').exists()).toBe(false)
    })
  })

  describe('réinitialisation du mot de passe', () => {
    it('requests a reset link without session', async () => {
      const { calls } = installAuthBackend()
      const { wrapper } = await mountApp('/forgot-password')

      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
      await wrapper.get('[data-testid="password-reset-email"]').setValue(ACTIVE_EMAIL)
      await submit(wrapper, 'password-reset-request-form')

      const post = calls.find((call) => call.method === 'POST' && call.url === '/api/password-resets')
      expect(post?.body).toEqual({ email: ACTIVE_EMAIL })
      expect(wrapper.get('[data-testid="password-reset-confirmation"]').text()).not.toBe('')
    })

    it('confirms with the same message whether the email exists or not', async () => {
      installAuthBackend()
      const known = await mountApp('/forgot-password')
      await known.wrapper.get('[data-testid="password-reset-email"]').setValue(ACTIVE_EMAIL)
      await submit(known.wrapper, 'password-reset-request-form')
      const knownMessage = known.wrapper.get('[data-testid="password-reset-confirmation"]').text()
      known.wrapper.unmount()

      installAuthBackend()
      const { wrapper } = await mountApp('/forgot-password')
      await wrapper.get('[data-testid="password-reset-email"]').setValue('nobody@example.com')
      await submit(wrapper, 'password-reset-request-form')

      expect(wrapper.get('[data-testid="password-reset-confirmation"]').text()).toBe(knownMessage)
    })

    it('opens the new password page of the emailed link and replaces the password', async () => {
      const { backend, calls } = installAuthBackend()
      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)

      expect(calls.some((call) => call.method === 'GET' && call.url === '/api/password-resets/' + RESET_TOKEN)).toBe(true)
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="new-password"]').attributes('type')).toBe('password')

      await wrapper.get('[data-testid="new-password"]').setValue('N3w-password-2026!')
      await submit(wrapper, 'new-password-form')

      const post = calls.find((call) => call.method === 'POST' && call.url === '/api/password-resets/' + RESET_TOKEN)
      expect(post?.body).toEqual({ password: 'N3w-password-2026!' })
      expect(backend.newPasswords).toEqual(['N3w-password-2026!'])
      expect(wrapper.find('[data-testid="password-reset-success"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="login-link"]').attributes('href')).toBe('/login')
      expect(wrapper.find('[data-testid="new-password-form"]').exists()).toBe(false)
    })

    it('makes the link usable only once', async () => {
      const { backend } = installAuthBackend()
      const first = await mountApp('/reset-password/' + RESET_TOKEN)
      await first.wrapper.get('[data-testid="new-password"]').setValue('N3w-password-2026!')
      await submit(first.wrapper, 'new-password-form')
      first.wrapper.unmount()

      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)

      expect(wrapper.get('[data-testid="password-reset-invalid"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="new-password-form"]').exists()).toBe(false)
      expect(backend.newPasswords).toEqual(['N3w-password-2026!'])
    })

    it('refuses an unknown link', async () => {
      installAuthBackend({ resetTokens: new Set() })

      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)

      expect(wrapper.find('[data-testid="password-reset-invalid"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="new-password-form"]').exists()).toBe(false)
    })

    it('refuses the link when it is used elsewhere while the page is open', async () => {
      const { backend } = installAuthBackend()
      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)
      backend.resetTokens.clear()

      await wrapper.get('[data-testid="new-password"]').setValue('N3w-password-2026!')
      await submit(wrapper, 'new-password-form')

      expect(backend.newPasswords).toEqual([])
      expect(wrapper.find('[data-testid="password-reset-invalid"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="password-reset-success"]').exists()).toBe(false)
    })

    it('does not accept a blank password', async () => {
      const { backend } = installAuthBackend()
      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)

      await submit(wrapper, 'new-password-form')

      expect(backend.newPasswords).toEqual([])
      expect(wrapper.get('[data-testid="password-reset-error"]').text()).not.toBe('')
      expect(wrapper.find('[data-testid="password-reset-success"]').exists()).toBe(false)
    })
  })
})
