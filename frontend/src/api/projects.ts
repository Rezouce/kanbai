import { apiFetch } from './http'

export interface Project {
  id: number
  name: string
  url: string | null
  archived: boolean
}

/** Error carrying the message to show to the developer. */
export class ProjectApiError extends Error {}

async function send(url: string, method: string, body?: unknown): Promise<Response> {
  const response = await apiFetch(url, {
    method,
    headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }) },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  if (response.ok) {
    return response
  }

  let message = `La requête a échoué (HTTP ${response.status}).`
  try {
    const payload = (await response.json()) as { error?: unknown; detail?: unknown } | null
    if (typeof payload?.error === 'string' && payload.error !== '') {
      message = payload.error
    } else if (typeof payload?.detail === 'string' && payload.detail !== '') {
      message = payload.detail
    } else if (response.status === 422) {
      message = 'Les données du projet sont invalides.'
    }
  } catch {
    // Non-JSON body: keep the generic message.
  }
  throw new ProjectApiError(message)
}

async function json<T>(url: string, method = 'GET', body?: unknown): Promise<T> {
  return (await (await send(url, method, body)).json()) as T
}

export const listProjects = (includeArchived = false): Promise<Project[]> =>
  json(includeArchived ? '/api/projects?includeArchived=1' : '/api/projects')
export const searchProjects = (q: string, includeArchived = false): Promise<Project[]> =>
  json(`/api/projects?q=${encodeURIComponent(q.trim())}${includeArchived ? '&includeArchived=1' : ''}`)
export const createProject = (data: { name: string; url?: string | null }): Promise<Project> =>
  json('/api/projects', 'POST', data)
export const updateProject = (id: number, data: { name?: string; url?: string | null }): Promise<Project> =>
  json(`/api/projects/${id}`, 'PATCH', data)
export async function deleteProject(id: number): Promise<void> {
  await send(`/api/projects/${id}`, 'DELETE')
}
export const archiveProject = (id: number): Promise<Project> => json(`/api/projects/${id}/archive`, 'POST')
export const reactivateProject = (id: number): Promise<Project> => json(`/api/projects/${id}/reactivate`, 'POST')
