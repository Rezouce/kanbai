import { apiFetch } from './http'

/** Status of a task as the Kanban columns name it (App\Domain\Task\TaskStatus values). */
export type KanbanStatus = 'todo' | 'in_progress' | 'done'

/**
 * Filters of the Kanban. Values of one filter are ORed, the filters are ANDed; an empty or
 * absent filter adds nothing.
 */
export interface KanbanFilters {
  projectIds?: number[]
  typeIds?: number[]
  assigneeIds?: number[]
  teamIds?: number[]
  statuses?: KanbanStatus[]
}

/** One item of a column: the task JSON of GET /api/tasks/{id}, as the backend serializes it. */
export interface KanbanItem {
  id: number
  title: string
  description: unknown
  dod: unknown
  project: { id: number; name: string }
  team: { id: number; name: string }
  type: { id: number; name: string }
  storyPoints: number | null
  status: KanbanStatus
  backlogPosition: number
  blocked: boolean
  readyForWork: boolean
  approvalCount: number
  requiredApprovals: number | null
  creator: { id: number; name: string; avatar: string | null }
  assignees: { id: number; name: string; avatar: string | null }[]
  createdAt: string
  updatedAt: string
}

export interface KanbanColumn {
  status: KanbanStatus
  title: string
  items: KanbanItem[]
}

/** Response of GET /api/teams/{teamId}/kanban. sprint is null when the team has no active sprint. */
export interface KanbanBoard {
  team: { id: number; name: string; archived: boolean }
  sprint: { id: number; number: number; name: string; startedAt: string } | null
  columns: KanbanColumn[]
}

/** Error message of a non-2xx response: the API {"error"} when there is one, else the generic one. */
async function failureMessage(response: Response, generic: string): Promise<string> {
  try {
    const body = (await response.json()) as { error?: unknown }
    if (typeof body.error === 'string' && body.error !== '') {
      return body.error
    }
  } catch {
    // Not JSON: keep the generic message.
  }
  return generic
}

/**
 * GET /api/teams/{teamId}/kanban with the filters as repeated query parameters (project, type,
 * assignee, team, status). Resolves with the parsed body, unchanged. Throws on a non-2xx response
 * (the API message when there is one: 404 unknown team, 422 invalid filter).
 */
export async function fetchKanban<T = KanbanBoard>(teamId: number, filters: KanbanFilters = {}): Promise<T> {
  const params = new URLSearchParams()
  for (const value of filters.projectIds ?? []) params.append('project', String(value))
  for (const value of filters.typeIds ?? []) params.append('type', String(value))
  for (const value of filters.assigneeIds ?? []) params.append('assignee', String(value))
  for (const value of filters.teamIds ?? []) params.append('team', String(value))
  for (const value of filters.statuses ?? []) params.append('status', value)

  const query = params.toString()
  const url = query === '' ? `/api/teams/${teamId}/kanban` : `/api/teams/${teamId}/kanban?${query}`
  const response = await apiFetch(url, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Kanban load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as T
}
