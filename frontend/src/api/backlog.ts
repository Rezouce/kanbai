import { apiFailure, apiFetch } from './http'

import { filtersToQuery, type TaskFilters } from './taskFilters'

/**
 * Target of a backlog move: exactly one of these shapes (App\Controller\Api\TaskBacklogPositionController).
 */
export type BacklogMoveTarget =
  | { position: 'top' | 'bottom' }
  | { beforeTaskId: number }
  | { afterTaskId: number }

/** One task of the team backlog after a move. */
export interface BacklogPosition {
  id: number
  backlogPosition: number
}

/** Response of PUT /api/tasks/{id}/backlog-position: the team backlog, ordered ASC. */
export interface BacklogPositions {
  items: BacklogPosition[]
}

/** Flags of the backlog, plus the combinable task filters (all optional). */
export interface BacklogFilters extends Partial<TaskFilters> {
  /** Done tasks are listed when true (hidden by default). */
  includeDone?: boolean
  /** Tasks in an active sprint are listed when true (hidden by default). */
  includeInActiveSprint?: boolean
}

/**
 * Moves a task in its team backlog (top, bottom, before or after another task).
 * Resolves with the team backlog after the move. Throws on a non-2xx response (the API message
 * when there is one: 409 task in an active sprint or archived, 422 invalid reference).
 */
export async function moveBacklogTask(taskId: number, target: BacklogMoveTarget): Promise<BacklogPositions> {
  const response = await apiFetch(`/api/tasks/${taskId}/backlog-position`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(target),
  })

  if (!response.ok) {
    throw await apiFailure(response, `Backlog move failed with HTTP ${response.status}`)
  }

  return (await response.json()) as BacklogPositions
}

/**
 * GET /api/teams/{teamId}/backlog with the flags as query parameters (both hidden by default) and
 * the task filters as repeated parameters (project, type, assignee, team, status).
 * Resolves with the parsed body, unchanged. Throws on a non-2xx response.
 * The response shape is the one of the backlog listing (TASK 035): typed by the caller.
 */
export async function fetchBacklog<T = unknown>(teamId: number, filters: BacklogFilters = {}): Promise<T> {
  const params = new URLSearchParams({
    includeDone: String(filters.includeDone ?? false),
    includeInActiveSprint: String(filters.includeInActiveSprint ?? false),
  })
  for (const [name, value] of filtersToQuery(filters)) params.append(name, value)
  const response = await apiFetch(`/api/teams/${teamId}/backlog?${params.toString()}`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw await apiFailure(response, `Backlog load failed with HTTP ${response.status}`)
  }

  return (await response.json()) as T
}
