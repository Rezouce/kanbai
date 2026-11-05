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
  const response = await fetch('/api/me', { headers: { Accept: 'application/json' } })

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
  const response = await fetch('/api/me/preferences', { headers: { Accept: 'application/json' } })

  if (!response.ok) {
    throw new Error(`Loading the preferences failed with HTTP ${response.status}`)
  }

  const body = (await response.json()) as { selectedTeamId: number | null }

  return body.selectedTeamId ?? null
}

/** Stores the selected team on the server (PUT /api/me/selected-team); null clears the selection. */
export async function selectTeam(teamId: number | null): Promise<void> {
  const response = await fetch('/api/me/selected-team', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ teamId }),
  })

  if (!response.ok) {
    throw new Error(`Selecting the team failed with HTTP ${response.status}`)
  }
}

/** Active teams (GET /api/teams). */
export async function fetchTeams(): Promise<TeamSummary[]> {
  const response = await fetch('/api/teams', { headers: { Accept: 'application/json' } })

  if (!response.ok) {
    throw new Error(`Loading the teams failed with HTTP ${response.status}`)
  }

  return (await response.json()) as TeamSummary[]
}
