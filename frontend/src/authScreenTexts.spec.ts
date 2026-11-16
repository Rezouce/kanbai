import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from './testing/mountApp'
import {
  ACCOUNT_DISABLED,
  ACTIVE_EMAIL,
  DEACTIVATED_EMAIL,
  INVALID_CREDENTIALS,
  INVITATION_TOKEN,
  PASSWORD,
  RESET_TOKEN,
  installAuthBackend,
} from './testing/fakeAuthBackend'

/**
 * TASK 176: texts of the authentication screens.
 *
 * - /login distinguishes three failures (login-error, role="alert"):
 *   429 of the login throttling: "Trop de tentatives ... réessayez dans N secondes", N read from the
 *   Retry-After header; 401 of a deactivated account (body {"error": "This account has been
 *   deactivated."}, only returned once the password is verified, so it does not allow account
 *   enumeration): a French message saying the account is deactivated; any other 401: invalid
 *   credentials. The English backend text is never shown as is.
 * - An invitation never expires: the invalid invitation message does not say "expiré".
 * - The password fields of the account creation and of the password reset show the server
 *   minimum ("12 caractères minimum") below the field (account-password-hint, new-password-hint),
 *   and the validation errors returned by the server are shown in French.
 */

const TOO_SHORT = 'This value is too short. It should have 12 characters or more.'

async function submit(wrapper: VueWrapper, form: string): Promise<void> {
  await wrapper.get(`[data-testid="${form}"]`).trigger('submit')
  await flushPromises()
}

function response(status: number, body: unknown, headers: Record<string, string> = {}): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: new Headers({ 'Content-Type': 'application/json', ...headers }),
    json: async () => body,
    text: async () => JSON.stringify(body),
  } as unknown as Response
}

/** Answers `method url` with `answer`, every other request with the fake auth backend. */
function intercept(method: string, url: string, answer: () => Response): void {
  const fallback = globalThis.fetch as (input: RequestInfo | URL, init?: RequestInit) => Promise<Response>
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const target = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      if ((init?.method ?? 'GET').toUpperCase() === method && target.split('?')[0] === url) {
        return answer()
      }
      return fallback(input, init)
    }),
  )
}

function shortPasswordViolation(): Response {
  return response(422, {
    type: 'https://symfony.com/errors/validation',
    title: 'Validation Failed',
    detail: `password: ${TOO_SHORT}`,
    violations: [{ propertyPath: 'password', title: TOO_SHORT }],
  })
}

async function login(wrapper: VueWrapper, email: string, password: string): Promise<string> {
  await wrapper.get('[data-testid="login-email"]').setValue(email)
  await wrapper.get('[data-testid="login-password"]').setValue(password)
  await submit(wrapper, 'login-form')

  const error = wrapper.get('[data-testid="login-error"]')
  expect(error.attributes('role')).toBe('alert')

  return error.text()
}

describe('textes des écrans d\'authentification (TASK 176)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('connexion', () => {
    it('tells how long to wait when the login throttling refuses the attempt', async () => {
      installAuthBackend()
      intercept('POST', '/api/login', () =>
        response(429, { error: 'Too many failed login attempts, please try again in 1 minute.' }, { 'Retry-After': '60' }),
      )
      const { wrapper } = await mountApp('/login')

      const message = await login(wrapper, ACTIVE_EMAIL, PASSWORD)

      expect(message).toContain('Trop de tentatives')
      expect(message).toContain('réessayez dans 60 secondes')
      expect(message).not.toContain('Identifiants invalides')
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
    })

    it('uses the waiting time of each answer', async () => {
      installAuthBackend()
      intercept('POST', '/api/login', () => response(429, { error: 'Too many failed login attempts.' }, { 'Retry-After': '120' }))
      const { wrapper } = await mountApp('/login')

      expect(await login(wrapper, ACTIVE_EMAIL, PASSWORD)).toContain('réessayez dans 120 secondes')
    })

    it('still says to retry later when the 429 has no Retry-After', async () => {
      installAuthBackend()
      intercept('POST', '/api/login', () => response(429, { error: 'Too many failed login attempts.' }))
      const { wrapper } = await mountApp('/login')

      const message = await login(wrapper, ACTIVE_EMAIL, PASSWORD)

      expect(message).toContain('Trop de tentatives')
      expect(message).not.toContain('Too many')
      expect(message).not.toMatch(/NaN|undefined|null/)
    })

    it('says that the account is deactivated, in French', async () => {
      installAuthBackend()
      const { wrapper } = await mountApp('/login')

      const message = await login(wrapper, DEACTIVATED_EMAIL, PASSWORD)

      expect(message).toContain('désactivé')
      expect(message).not.toContain(ACCOUNT_DISABLED)
      expect(message).not.toContain('Identifiants invalides')
      expect(wrapper.find('[data-testid="nav-backlog"]').exists()).toBe(false)
    })

    it('reports invalid credentials for a wrong password, without mentioning a deactivation', async () => {
      installAuthBackend()
      const { wrapper } = await mountApp('/login')

      const message = await login(wrapper, ACTIVE_EMAIL, 'wrong password')

      expect(message).toContain('Identifiants invalides')
      expect(message).not.toContain(INVALID_CREDENTIALS)
      expect(message).not.toContain('désactivé')
      expect(message).not.toContain('Trop de tentatives')
    })

    it('gives a deactivated account with a wrong password the invalid credentials message', async () => {
      installAuthBackend()
      const { wrapper } = await mountApp('/login')

      const message = await login(wrapper, DEACTIVATED_EMAIL, 'wrong password')

      expect(message).toContain('Identifiants invalides')
      expect(message).not.toContain('désactivé')
    })
  })

  describe('invitation', () => {
    it('does not claim that an invitation can expire', async () => {
      installAuthBackend({ invitations: new Map() })

      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      const message = wrapper.get('[data-testid="invitation-invalid"]').text()
      expect(message).not.toBe('')
      expect(message.toLowerCase()).not.toContain('expir')
    })

    it('shows the 12 characters minimum below the password field', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      expect(wrapper.get('[data-testid="account-password-hint"]').text()).toContain('12 caractères minimum')
    })

    it('shows a too short password refused by the server in French', async () => {
      installAuthBackend()
      intercept('POST', `/api/invitations/${INVITATION_TOKEN}/accept`, shortPasswordViolation)
      const { wrapper } = await mountApp('/invitations/' + INVITATION_TOKEN)

      await wrapper.get('[data-testid="account-name"]').setValue('Carol')
      await wrapper.get('[data-testid="account-password"]').setValue('short pass')
      await submit(wrapper, 'account-creation-form')

      const error = wrapper.get('[data-testid="account-creation-error"]').text()
      expect(error).toContain('12 caractères')
      expect(error).not.toContain('This value')
      expect(wrapper.find('[data-testid="account-created"]').exists()).toBe(false)
    })
  })

  describe('réinitialisation du mot de passe', () => {
    it('shows the 12 characters minimum below the password field', async () => {
      installAuthBackend()

      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)

      expect(wrapper.get('[data-testid="new-password-hint"]').text()).toContain('12 caractères minimum')
    })

    it('shows a too short password refused by the server in French', async () => {
      installAuthBackend()
      intercept('POST', `/api/password-resets/${RESET_TOKEN}`, shortPasswordViolation)
      const { wrapper } = await mountApp('/reset-password/' + RESET_TOKEN)

      await wrapper.get('[data-testid="new-password"]').setValue('short pass')
      await submit(wrapper, 'new-password-form')

      const error = wrapper.get('[data-testid="password-reset-error"]').text()
      expect(error).toContain('12 caractères')
      expect(error).not.toContain('This value')
      expect(wrapper.find('[data-testid="password-reset-success"]').exists()).toBe(false)
    })
  })
})
