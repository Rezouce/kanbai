/** Listener called when an API call answers 401 (no valid session). */
type UnauthorizedListener = () => void

const listeners = new Set<UnauthorizedListener>()

/** Subscribes to 401 answers (except the one of POST /api/login). Returns the unsubscribe function. */
export function onUnauthorized(listener: UnauthorizedListener): () => void {
  listeners.add(listener)

  return () => {
    listeners.delete(listener)
  }
}

function isLogin(input: RequestInfo | URL, init?: RequestInit): boolean {
  const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
  const method = (init?.method ?? (typeof input === 'object' && 'method' in input ? input.method : 'GET')).toUpperCase()

  return method === 'POST' && url.split('?')[0] === '/api/login'
}

/** fetch() that reports 401 answers to the subscribers. The global fetch is resolved at call time. */
export async function apiFetch(input: RequestInfo | URL, init?: RequestInit): Promise<Response> {
  const response = await fetch(input, init)
  if (response.status === 401 && !isLogin(input, init)) {
    for (const listener of [...listeners]) {
      listener()
    }
  }

  return response
}

/**
 * Message of an API error body: {"error"}, else the first problem+json violation title, else
 * the problem+json "detail", else the fallback. Robust to non-object bodies.
 */
export function apiErrorMessage(body: unknown, fallback: string): string {
  if (typeof body !== 'object' || body === null) {
    return fallback
  }
  const { error, violations, detail } = body as { error?: unknown; violations?: unknown; detail?: unknown }
  if (typeof error === 'string' && error !== '') {
    return error
  }
  if (Array.isArray(violations)) {
    const title = (violations[0] as { title?: unknown } | undefined)?.title
    if (typeof title === 'string' && title !== '') {
      return title
    }
  }
  if (typeof detail === 'string' && detail !== '') {
    return detail
  }

  return fallback
}

/**
 * Failure of an API call (TASK 188): the message is the API {"error"} (or the generic one), `status`
 * the HTTP status and `code` the machine code of the refusal (`code`, else `violation`), null when
 * the body has none. The screens translate the code (apiErrorLabel in components/display/frenchDisplay).
 */
export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string | null = null,
  ) {
    super(message)
  }
}

/** Machine code of an API error body: `code`, else `violation` (string); null otherwise. */
export function apiErrorCode(body: unknown): string | null {
  if (typeof body !== 'object' || body === null) {
    return null
  }
  const { code, violation } = body as { code?: unknown; violation?: unknown }
  if (typeof code === 'string' && code !== '') {
    return code
  }
  if (typeof violation === 'string' && violation !== '') {
    return violation
  }

  return null
}

/** ApiError of a non-2xx response: the API {"error"} when there is one, else the generic message. */
export async function apiFailure(response: Response, generic: string): Promise<ApiError> {
  let message = generic
  let code: string | null = null
  try {
    const body = (await response.json()) as { error?: unknown }
    if (typeof body.error === 'string' && body.error !== '') {
      message = body.error
    }
    code = apiErrorCode(body)
  } catch {
    // Not JSON: keep the generic message.
  }

  return new ApiError(message, response.status, code)
}
