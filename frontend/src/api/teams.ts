import { apiFetch } from './http'

export interface ManagedTeam {
  id: number
  name: string
  archived: boolean
  actions: { archive: boolean; reactivate: boolean; delete: boolean }
}

export interface TeamMember {
  id: number
  email: string
  name: string
  avatar: string | null
  active: boolean
}

/** Error carrying the message to show to the developer. */
export class TeamApiError extends Error {}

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
    const payload = (await response.json()) as unknown
    if (Array.isArray(payload)) {
      const first = payload[0] as { message?: string } | undefined
      message = first?.message ?? "Le nom de l'équipe est invalide."
    } else if (payload && typeof (payload as { error?: unknown }).error === 'string') {
      message = (payload as { error: string }).error
    }
  } catch {
    // Non-JSON body: keep the generic message.
  }
  throw new TeamApiError(message)
}

async function json<T>(url: string, method = 'GET', body?: unknown): Promise<T> {
  return (await (await send(url, method, body)).json()) as T
}

export const fetchManagedTeams = (): Promise<ManagedTeam[]> => json('/api/teams/management')
export const createTeam = (name: string): Promise<unknown> => json('/api/teams', 'POST', { name })
export const renameTeam = (id: number, name: string): Promise<unknown> => json(`/api/teams/${id}`, 'PATCH', { name })
export const archiveTeam = (id: number): Promise<unknown> => json(`/api/teams/${id}/archive`, 'POST')
export const reactivateTeam = (id: number): Promise<unknown> => json(`/api/teams/${id}/reactivate`, 'POST')
export async function deleteTeam(id: number): Promise<void> {
  await send(`/api/teams/${id}`, 'DELETE', { confirmed: true })
}
export const fetchTeamMembers = (id: number): Promise<TeamMember[]> => json(`/api/teams/${id}/members`)
export const fetchAssignableDevelopers = (): Promise<TeamMember[]> => json('/api/developers/assignable')
export const addTeamMember = (teamId: number, developerId: number): Promise<TeamMember[]> =>
  json(`/api/teams/${teamId}/members/${developerId}`, 'PUT')
export async function removeTeamMember(teamId: number, developerId: number): Promise<void> {
  await send(`/api/teams/${teamId}/members/${developerId}`, 'DELETE')
}
