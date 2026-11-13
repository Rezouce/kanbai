import { apiFetch } from './http'

export interface HealthStatus {
  status: string
  database: string
}

/**
 * Calls the backend health endpoint (GET /api/health).
 * Throws when the backend answers with a non-2xx status.
 */
export async function fetchHealth(): Promise<HealthStatus> {
  const response = await apiFetch('/api/health', {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(`Health check failed with HTTP ${response.status}`)
  }

  return (await response.json()) as HealthStatus
}
