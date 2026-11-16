import { apiFetch } from './http'

export interface TaskType {
  id: number
  name: string
}

export interface DeletionImpact {
  taskCount: number
  teams: { id: number; name: string; archived: boolean; associated: boolean; taskCount: number }[]
}

export interface TeamTaskType {
  taskType: TaskType
  requiredApprovals: number
  storyPointsRequired: boolean
}

export type ReassignmentScope = 'all' | 'unfinished'

/** Error carrying the message to show to the developer, and the HTTP status. */
export class TaskTypeApiError extends Error {
  readonly status: number

  constructor(message: string, status: number) {
    super(message)
    this.status = status
  }
}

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
    // {"error"} for business refusals, problem+json {"violations": [{"title"}]} for #[MapRequestPayload].
    const payload = (await response.json()) as { error?: unknown; violations?: { title?: string }[] }
    if (typeof payload.error === 'string') {
      message = payload.error
    } else if (Array.isArray(payload.violations) && payload.violations[0]?.title) {
      message = payload.violations[0].title
    }
  } catch {
    // Non-JSON body: keep the generic message.
  }
  throw new TaskTypeApiError(message, response.status)
}

async function json<T>(url: string, method = 'GET', body?: unknown): Promise<T> {
  return (await (await send(url, method, body)).json()) as T
}

export const fetchTaskTypes = (): Promise<TaskType[]> => json('/api/task-types')
export const createTaskType = (name: string): Promise<TaskType> => json('/api/task-types', 'POST', { name })
export const renameTaskType = (id: number, name: string): Promise<TaskType> =>
  json(`/api/task-types/${id}`, 'PATCH', { name })
export const fetchDeletionImpact = (id: number): Promise<DeletionImpact> =>
  json(`/api/task-types/${id}/deletion-impact`)
export async function deleteTaskType(id: number, replacementTaskTypeId?: number): Promise<void> {
  await send(
    `/api/task-types/${id}`,
    'DELETE',
    replacementTaskTypeId === undefined ? { confirmed: true } : { confirmed: true, replacementTaskTypeId },
  )
}

export const fetchTeamTaskTypes = (teamId: number): Promise<TeamTaskType[]> => json(`/api/teams/${teamId}/task-types`)
export const associateTaskType = (teamId: number, typeId: number): Promise<TeamTaskType> =>
  json(`/api/teams/${teamId}/task-types/${typeId}`, 'PUT')
export const updateTeamRules = (
  teamId: number,
  typeId: number,
  rules: { requiredApprovals: number; storyPointsRequired: boolean },
): Promise<TeamTaskType> => json(`/api/teams/${teamId}/task-types/${typeId}`, 'PATCH', rules)
export async function dissociateTaskType(
  teamId: number,
  typeId: number,
  reassignment?: { replacementTaskTypeId: number; scope: ReassignmentScope },
): Promise<void> {
  await send(`/api/teams/${teamId}/task-types/${typeId}`, 'DELETE', reassignment)
}
