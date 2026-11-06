import { vi } from 'vitest'
import { installAccountBackend, type FakeAccountBackend, type RecordedCall } from './fakeAccountBackend'

/**
 * Fake backend of the authentication pages (TASK 080), installed as global fetch on top of the
 * shell backend (fakeAccountBackend: /api/me, /api/me/preferences, /api/teams, ...). It answers the
 * real routes with the real status codes and bodies:
 * - POST /api/login {"email","password"}: 200 DeveloperView and the session opens; 401 {"error"}
 *   otherwise. Like the real API, a deactivated account with the right password gets a specific
 *   error text, any other failure the generic one (the UI must not show the difference).
 * - POST /api/logout: 204.
 * - POST /api/invitations {"email"} (session required): 201 {"id","email"}; 409 {"error"} for the
 *   email of an existing account; 422 (violations) for an invalid email. Inviting an already
 *   invited email again re-sends a new link (201).
 * - GET /api/invitations/{token}: 200 {"email"} when pending, 404 {"error"} otherwise.
 * - POST /api/invitations/{token}/accept (multipart: name, password, optional avatar): 201
 *   DeveloperView and the invitation is used; 422 for a blank name or password; 404 {"error"}.
 *   The invitee is not logged in.
 * - POST /api/password-resets {"email"}: 202 with the same body whatever the email.
 * - GET /api/password-resets/{token}: 200 {"valid": true} or 404 {"error"}.
 * - POST /api/password-resets/{token} {"password"}: 204 then the token is used; 422 for a blank
 *   password; 404 {"error"} for an unknown or used token.
 */

export const ACTIVE_EMAIL = 'bob@example.com'
export const DEACTIVATED_EMAIL = 'dora@example.com'
export const PASSWORD = 'correct horse battery staple'
export const INVITATION_TOKEN = 'inv_' + 'a'.repeat(43)
export const INVITED_EMAIL = 'carol@example.com'
export const RESET_TOKEN = 'rst_' + 'b'.repeat(43)
export const REGISTERED_EMAIL = 'alice@example.com'

export const INVALID_CREDENTIALS = 'Invalid credentials.'
export const ACCOUNT_DISABLED = 'Your account has been deactivated.'

export interface FakeAuthBackend extends FakeAccountBackend {
  /** Pending invitations: token => invited email. */
  invitations: Map<string, string>
  /** Usable password reset tokens. */
  resetTokens: Set<string>
  /** Emails that already have an account. */
  registeredEmails: Set<string>
  /** Invited emails, in order (one entry per sent invitation). */
  sentInvitations: string[]
  /** Accounts created from an invitation. */
  createdAccounts: { email: string; name: string; password: string; avatar: File | null }[]
  /** New passwords set by reset links. */
  newPasswords: string[]
}

export interface AuthCall extends RecordedCall {
  /** Multipart body, when the request sent a FormData. */
  form: FormData | null
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: new Headers(body === undefined ? {} : { 'Content-Type': 'application/json' }),
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function violations(propertyPath: string, title: string): unknown {
  return {
    type: 'https://symfony.com/errors/validation',
    title: 'Validation Failed',
    detail: `${propertyPath}: ${title}`,
    violations: [{ propertyPath, title }],
  }
}

const EMAIL_PATTERN = /^[^@\s]+@[^@\s]+\.[^@\s]+$/

function answer(backend: FakeAuthBackend, method: string, path: string, body: unknown, form: FormData | null): Response | null {
  if (path === '/api/login' && method === 'POST') {
    const { email, password } = (body ?? {}) as { email?: string; password?: string }
    if (email === ACTIVE_EMAIL && password === PASSWORD) {
      backend.authenticated = true
      return jsonResponse(200, { id: 1, email: ACTIVE_EMAIL, name: 'Bob', avatar: null })
    }
    if (email === DEACTIVATED_EMAIL && password === PASSWORD) {
      return jsonResponse(401, { error: ACCOUNT_DISABLED })
    }
    return jsonResponse(401, { error: INVALID_CREDENTIALS })
  }

  if (path === '/api/logout' && method === 'POST') {
    backend.authenticated = false
    return jsonResponse(204)
  }

  if (path === '/api/invitations' && method === 'POST') {
    if (!backend.authenticated) {
      return jsonResponse(401, { error: 'Authentication required.' })
    }
    const email = String((body as { email?: string } | undefined)?.email ?? '').trim().toLowerCase()
    if (!EMAIL_PATTERN.test(email)) {
      return jsonResponse(422, violations('email', 'This value is not a valid email address.'))
    }
    if (backend.registeredEmails.has(email)) {
      return jsonResponse(409, { error: `A developer account already uses the email "${email}".` })
    }
    backend.sentInvitations.push(email)
    return jsonResponse(201, { id: backend.sentInvitations.length, email })
  }

  const invitation = path.match(/^\/api\/invitations\/([A-Za-z0-9_-]+)(\/accept)?$/)
  if (invitation) {
    const [, token, accept] = invitation
    const email = backend.invitations.get(token)
    if (!accept && method === 'GET') {
      return email === undefined
        ? jsonResponse(404, { error: 'Invitation not found or no longer valid.' })
        : jsonResponse(200, { email })
    }
    if (accept && method === 'POST') {
      if (email === undefined) {
        return jsonResponse(404, { error: 'Invitation not found or no longer valid.' })
      }
      const name = String(form?.get('name') ?? '').trim()
      const password = String(form?.get('password') ?? '')
      if (name === '') {
        return jsonResponse(422, violations('name', 'This value should not be blank.'))
      }
      if (password.trim() === '') {
        return jsonResponse(422, violations('password', 'This value should not be blank.'))
      }
      const avatar = form?.get('avatar')
      backend.invitations.delete(token)
      backend.registeredEmails.add(email)
      backend.createdAccounts.push({ email, name, password, avatar: avatar instanceof File ? avatar : null })
      return jsonResponse(201, { id: 42, email, name, avatar: avatar instanceof File ? '/api/developers/42/avatar' : null })
    }
  }

  if (path === '/api/password-resets' && method === 'POST') {
    const email = String((body as { email?: string } | undefined)?.email ?? '').trim()
    if (!EMAIL_PATTERN.test(email)) {
      return jsonResponse(422, violations('email', 'This value is not a valid email address.'))
    }
    return jsonResponse(202, { message: 'If an active account uses this email, a password reset link has been sent to it.' })
  }

  const reset = path.match(/^\/api\/password-resets\/([A-Za-z0-9_-]+)$/)
  if (reset) {
    const token = reset[1]
    if (method === 'GET') {
      return backend.resetTokens.has(token)
        ? jsonResponse(200, { valid: true })
        : jsonResponse(404, { error: 'Password reset link not found or no longer valid.' })
    }
    if (method === 'POST') {
      if (!backend.resetTokens.has(token)) {
        return jsonResponse(404, { error: 'Password reset link not found or no longer valid.' })
      }
      const password = String((body as { password?: string } | undefined)?.password ?? '')
      if (password.trim() === '') {
        return jsonResponse(422, violations('password', 'This value should not be blank.'))
      }
      backend.resetTokens.delete(token)
      backend.newPasswords.push(password)
      return jsonResponse(204)
    }
  }

  return null
}

/**
 * Installs the fake backend as global fetch and returns it with the recorded calls.
 * Defaults: anonymous visitor, one pending invitation (INVITATION_TOKEN for INVITED_EMAIL),
 * one usable reset token (RESET_TOKEN), REGISTERED_EMAIL and ACTIVE_EMAIL already registered.
 */
export function installAuthBackend(overrides: Partial<FakeAuthBackend> = {}): {
  backend: FakeAuthBackend
  calls: AuthCall[]
} {
  const { backend: account } = installAccountBackend({ authenticated: false, ...overrides })
  const accountFetch = globalThis.fetch as (input: RequestInfo | URL, init?: RequestInit) => Promise<Response>

  const backend = Object.assign(account, {
    invitations: new Map([[INVITATION_TOKEN, INVITED_EMAIL]]),
    resetTokens: new Set([RESET_TOKEN]),
    registeredEmails: new Set([REGISTERED_EMAIL, ACTIVE_EMAIL, DEACTIVATED_EMAIL]),
    sentInvitations: [] as string[],
    createdAccounts: [] as FakeAuthBackend['createdAccounts'],
    newPasswords: [] as string[],
    ...overrides,
  }) as FakeAuthBackend

  const calls: AuthCall[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const method = (init?.method ?? 'GET').toUpperCase()
      const form = init?.body instanceof FormData ? init.body : null
      const body = typeof init?.body === 'string' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body, form })
      return answer(backend, method, url.split('?')[0], body, form) ?? accountFetch(input, init)
    }),
  )

  return { backend, calls }
}
