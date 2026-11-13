import { apiFetch } from './http'

import { AccountApiError } from './account'

export interface DeveloperStatus {
  id: number
  email: string
  name: string
  avatar: string | null
  active: boolean
}

async function call<T>(url: string, method = 'GET'): Promise<T> {
  const response = await apiFetch(url, { method, headers: { Accept: 'application/json' } })
  if (!response.ok) {
    let message = `La requête a échoué (HTTP ${response.status}).`
    try {
      const payload = (await response.json()) as { error?: unknown }
      if (typeof payload.error === 'string') {
        message = payload.error
      }
    } catch {
      // Non-JSON body: keep the generic message.
    }
    throw new AccountApiError(message)
  }
  return (await response.json()) as T
}

/** Every developer, deactivated ones included (GET /api/developers). */
export const fetchDevelopers = (): Promise<DeveloperStatus[]> => call('/api/developers')
export const deactivateDeveloper = (id: number): Promise<DeveloperStatus> => call(`/api/developers/${id}/deactivate`, 'POST')
export const reactivateDeveloper = (id: number): Promise<DeveloperStatus> => call(`/api/developers/${id}/reactivate`, 'POST')
