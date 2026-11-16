import { apiFetch } from './http'

/** Error of an authentication API call, with the HTTP status and a readable message. */
export class AuthApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    /** Seconds to wait, from the Retry-After header (429), or null. */
    public readonly retryAfter: number | null = null,
  ) {
    super(message)
  }
}

function retryAfterSeconds(response: Response): number | null {
  const value = response.headers?.get('Retry-After') ?? null
  if (value === null || !/^\d+$/.test(value.trim())) {
    return null
  }

  return Number(value.trim())
}

async function failure(response: Response, fallback: string): Promise<AuthApiError> {
  let message = fallback
  try {
    const body = (await response.json()) as { error?: string; violations?: { title?: string }[]; detail?: string }
    message = body.error ?? body.violations?.[0]?.title ?? body.detail ?? fallback
  } catch {
    // No JSON body: keep the fallback message.
  }

  return new AuthApiError(response.status, message, retryAfterSeconds(response))
}

async function send(url: string, init: RequestInit, fallback: string): Promise<Response> {
  const response = await apiFetch(url, init)
  if (!response.ok) {
    throw await failure(response, fallback)
  }

  return response
}

function json(method: string, body: unknown): RequestInit {
  return {
    method,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(body),
  }
}

/** POST /api/login. Throws AuthApiError (401) on bad credentials. */
export async function login(email: string, password: string): Promise<void> {
  await send('/api/login', json('POST', { email, password }), 'Login failed.')
}

/** POST /api/invitations (session required). */
export async function inviteDeveloper(email: string): Promise<void> {
  await send('/api/invitations', json('POST', { email }), 'The invitation could not be sent.')
}

/** GET /api/invitations/{token}: the invited email. Throws AuthApiError (404) when invalid. */
export async function fetchInvitation(token: string): Promise<{ email: string }> {
  const response = await send(`/api/invitations/${encodeURIComponent(token)}`, { headers: { Accept: 'application/json' } }, 'Invalid invitation.')

  return (await response.json()) as { email: string }
}

/** POST /api/invitations/{token}/accept (multipart). */
export async function acceptInvitation(token: string, name: string, password: string, avatar: File | null): Promise<void> {
  const form = new FormData()
  form.append('name', name)
  form.append('password', password)
  if (avatar !== null) {
    form.append('avatar', avatar)
  }
  await send(`/api/invitations/${encodeURIComponent(token)}/accept`, { method: 'POST', headers: { Accept: 'application/json' }, body: form }, 'The account could not be created.')
}

/** POST /api/password-resets. */
export async function requestPasswordReset(email: string): Promise<void> {
  await send('/api/password-resets', json('POST', { email }), 'The request could not be sent.')
}

/** GET /api/password-resets/{token}. Throws AuthApiError (404) when invalid. */
export async function checkPasswordReset(token: string): Promise<void> {
  await send(`/api/password-resets/${encodeURIComponent(token)}`, { headers: { Accept: 'application/json' } }, 'Invalid link.')
}

/** POST /api/password-resets/{token}. */
export async function resetPassword(token: string, password: string): Promise<void> {
  await send(`/api/password-resets/${encodeURIComponent(token)}`, json('POST', { password }), 'The password could not be changed.')
}

/** POST /api/logout. */
export async function logout(): Promise<void> {
  await send('/api/logout', { method: 'POST', headers: { Accept: 'application/json' } }, 'Logout failed.')
}
