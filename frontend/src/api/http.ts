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
