import { apiFetch } from './http'

/** Clé provide/inject : le shell fournit le développeur courant (Ref<CurrentDeveloper | null>). */
export const CURRENT_DEVELOPER_KEY = 'currentDeveloper'

/** Clé provide/inject : le shell fournit l'équipe sélectionnée dans le header (Ref<number | null>). */
export const SELECTED_TEAM_ID_KEY = 'selectedTeamId'
/** Injection key of the shell function `() => Promise<void>` reloading the header team list. */
export const RELOAD_TEAMS_KEY = 'reloadTeams'
/** Injection key of the Ref<boolean> telling whether the selected team is archived (consultation mode). */
export const SELECTED_TEAM_ARCHIVED_KEY = 'selectedTeamArchived'

/** Active developer returned by GET /api/me. */
export interface CurrentDeveloper {
  id: number
  email: string
  name: string
  avatar: string | null
}

/** Team listed by GET /api/teams. */
export interface TeamSummary {
  id: number
  name: string
  archived: boolean
}

/**
 * Current developer (GET /api/me).
 * Resolves null when there is no active session (401: anonymous or deactivated account).
 */
export async function fetchCurrentDeveloper(): Promise<CurrentDeveloper | null> {
  const response = await apiFetch('/api/me', { headers: { Accept: 'application/json' } })

  if (response.status === 401) {
    return null
  }
  if (!response.ok) {
    throw new Error(`Loading the account failed with HTTP ${response.status}`)
  }

  return (await response.json()) as CurrentDeveloper
}

/** Team selected by the developer, kept on the server (GET /api/me/preferences); null when none. */
export async function fetchSelectedTeamId(): Promise<number | null> {
  const response = await apiFetch('/api/me/preferences', { headers: { Accept: 'application/json' } })

  if (!response.ok) {
    throw new Error(`Loading the preferences failed with HTTP ${response.status}`)
  }

  const body = (await response.json()) as { selectedTeamId: number | null }

  return body.selectedTeamId ?? null
}

/** Stores the selected team on the server (PUT /api/me/selected-team); null clears the selection. */
export async function selectTeam(teamId: number | null): Promise<void> {
  const response = await apiFetch('/api/me/selected-team', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ teamId }),
  })

  if (!response.ok) {
    throw new Error(`Selecting the team failed with HTTP ${response.status}`)
  }
}

/** Active teams (GET /api/teams); archived ones too with includeArchived. */
export async function fetchTeams(options: { includeArchived?: boolean } = {}): Promise<TeamSummary[]> {
  const response = await apiFetch(options.includeArchived ? '/api/teams?includeArchived=true' : '/api/teams', { headers: { Accept: 'application/json' } })

  if (!response.ok) {
    throw new Error(`Loading the teams failed with HTTP ${response.status}`)
  }

  return (await response.json()) as TeamSummary[]
}

/** Settings of the current developer (GET /api/me/settings); the only response carrying the MCP token. */
export interface AccountSettings extends CurrentDeveloper {
  mcpToken: string
}

/** Error carrying the message to show to the developer. */
export class AccountApiError extends Error {}

async function readError(response: Response): Promise<AccountApiError> {
  let message = `La requête a échoué (HTTP ${response.status}).`
  try {
    const payload = (await response.json()) as { error?: unknown; violations?: { title?: string }[] }
    if (typeof payload.error === 'string') {
      message = payload.error
    } else if (Array.isArray(payload.violations) && payload.violations[0]?.title) {
      message = payload.violations[0].title
    }
  } catch {
    // Non-JSON body: keep the generic message.
  }
  return new AccountApiError(message)
}

async function sendJson<T>(url: string, init: RequestInit): Promise<T> {
  const response = await apiFetch(url, { ...init, headers: { Accept: 'application/json', ...(init.headers ?? {}) } })
  if (!response.ok) {
    throw await readError(response)
  }
  return (await response.json()) as T
}

export const fetchAccountSettings = (): Promise<AccountSettings> => sendJson('/api/me/settings', {})

export const renameAccount = (name: string): Promise<CurrentDeveloper> =>
  sendJson('/api/me', { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name }) })

export function uploadAvatar(file: File): Promise<CurrentDeveloper> {
  const form = new FormData()
  form.append('avatar', file)
  return sendJson('/api/me/avatar', { method: 'POST', body: form })
}
