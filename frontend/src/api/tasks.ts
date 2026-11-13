import { apiFetch } from './http'

import type { Attachment } from './attachments'
import type { ClosedSprintArchive, ClosedSprintItem, ClosedSprintOccurrence } from './sprints'

/** A TipTap/ProseMirror JSON document ({type: 'doc', content: [...]}); null = empty. */
export type RichTextDocument = Record<string, unknown>

export interface Reference {
  id: number
  name: string
}

export interface DeveloperSummary {
  id: number
  name: string
  avatar: string | null
}

/** The task JSON of the API (App\Dto\TaskView). */
export interface Task {
  id: number
  /** Optimistic lock counter (TASK 136): sent back with PATCH /api/tasks/{id}. */
  version: number
  title: string
  description: RichTextDocument | null
  dod: RichTextDocument | null
  project: Reference
  team: Reference
  type: Reference
  storyPoints: number | null
  status: 'todo' | 'in_progress' | 'done'
  backlogPosition: number
  blocked: boolean
  readyForWork: boolean
  approvalCount: number
  requiredApprovals: number | null
  creator: DeveloperSummary
  assignees: DeveloperSummary[]
  createdAt: string
  updatedAt: string
}

/**
 * DELETE /api/tasks/{id} (TASK 034): archives the task when it took part in a sprint (comment
 * mandatory), deletes it physically otherwise. Throws on a non-2xx response (the API message).
 */
export async function deleteTask(id: number, comment?: string): Promise<void> {
  const response = await apiFetch(`/api/tasks/${id}`, {
    method: 'DELETE',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(comment === undefined ? { confirmed: true } : { comment, confirmed: true }),
  })

  if (!response.ok) {
    let message = `Task deletion failed with HTTP ${response.status}`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // keep the generic message
    }
    throw new Error(message)
  }
}

/** Failure of PATCH /api/tasks/{id}: carries the HTTP status and the API `code` (e.g. `task_version_conflict`). */
export class TaskUpdateError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string | null = null,
  ) {
    super(message)
  }
}

/** Partial update: an absent key is unchanged, null clears description / dod. */
export interface TaskPatch {
  /** The version of the task as read: a stale one is refused with 409 `task_version_conflict`. */
  version?: number
  title?: string
  description?: RichTextDocument | null
  dod?: RichTextDocument | null
  storyPoints?: number | null
  /** An existing active project (no project creation through this endpoint). */
  projectId?: number
  /** A type associated with the team of the task. */
  typeId?: number
}

/**
 * PATCH /api/tasks/{id} with only the given keys; resolves with the task detail.
 * Throws on a non-2xx response (the API message, {"error"}, when there is one).
 */
export async function updateTask(id: number, patch: TaskPatch): Promise<Task> {
  const response = await apiFetch(`/api/tasks/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(patch),
  })

  if (!response.ok) {
    let message = `Task update failed with HTTP ${response.status}`
    let code: string | null = null
    try {
      const body = (await response.json()) as { error?: unknown; code?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
      if (typeof body.code === 'string') {
        code = body.code
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new TaskUpdateError(message, response.status, code)
  }

  return (await response.json()) as Task
}

/**
 * PUT /api/tasks/{id}/status with {status}; resolves with the task JSON. Throws with the API
 * message ({"error"}) on a refusal, or a generic message when the response is not JSON.
 */
export async function updateTaskStatus(id: number, status: Task['status']): Promise<Task> {
  const response = await apiFetch(`/api/tasks/${id}/status`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ status }),
  })

  if (!response.ok) {
    let message = `Le changement de statut a échoué (HTTP ${response.status}).`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new Error(message)
  }

  return (await response.json()) as Task
}

/** A blocking/unblocking cycle of a task in its history (dates RFC 3339, UTC). */
export interface TaskBlockage {
  id: number
  comment: string
  blockedAt: string
  blockedBy: DeveloperSummary
  unblockedAt: string | null
  unblockedBy: DeveloperSummary | null
}

/** A sprint a task took part in, with the data of the participation (never the current task). */
export interface TaskHistorySprint {
  sprint: {
    id: number
    number: number
    name: string
    team: { id: number; name: string; archived: boolean }
    startedAt: string
    endedAt: string | null
  }
  occurrence: ClosedSprintOccurrence
  closingComment: ClosedSprintItem['closingComment']
  blockages: TaskBlockage[]
}

/** Response of GET /api/tasks/{id}/history. */
export interface TaskHistory {
  task: Task
  archive: ClosedSprintArchive | null
  sprints: TaskHistorySprint[]
  blockages: TaskBlockage[]
}

/**
 * History of a task: its sprints (chronological order) and blockages (TASK 056). Throws on a
 * non-2xx response (the API message when there is one: 404 unknown task).
 */
export async function fetchTaskHistory(taskId: number): Promise<TaskHistory> {
  const response = await apiFetch(`/api/tasks/${taskId}/history`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    let message = `Task history load failed with HTTP ${response.status}`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new Error(message)
  }

  return (await response.json()) as TaskHistory
}

async function sendAssignment(url: string, method: 'POST' | 'DELETE'): Promise<Task> {
  const response = await apiFetch(url, { method, headers: { Accept: 'application/json' } })

  if (!response.ok) {
    let message = `Task assignment failed with HTTP ${response.status}`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new Error(message)
  }

  return (await response.json()) as Task
}

/** Assigns the logged-in developer (POST /api/tasks/{id}/assignees/me); resolves with the task JSON. */
export function assignSelf(taskId: number): Promise<Task> {
  return sendAssignment(`/api/tasks/${taskId}/assignees/me`, 'POST')
}

/** Removes an assignee (DELETE /api/tasks/{id}/assignees/{developerId}); resolves with the task JSON. */
export function unassignDeveloper(taskId: number, developerId: number): Promise<Task> {
  return sendAssignment(`/api/tasks/${taskId}/assignees/${developerId}`, 'DELETE')
}

/**
 * Moves a task to another team (POST /api/tasks/{id}/team); resolves with the task JSON. Throws with
 * the API message on a refusal (409 active sprint, 422 invalid team / type).
 */
export async function changeTaskTeam(taskId: number, teamId: number, typeId?: number): Promise<Task> {
  const response = await apiFetch(`/api/tasks/${taskId}/team`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(typeId === undefined ? { teamId } : { teamId, typeId }),
  })

  if (!response.ok) {
    let message = `Le changement d'équipe a échoué (HTTP ${response.status}).`
    try {
      const body = (await response.json()) as { error?: unknown; violations?: { title?: string }[] }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      } else if (Array.isArray(body.violations) && body.violations[0]?.title) {
        message = body.violations[0].title
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new Error(message)
  }

  return (await response.json()) as Task
}

/** A comment of the task detail (App\Dto\CommentView). */
export interface TaskComment {
  id: number
  author: DeveloperSummary
  content: RichTextDocument | null
  attachments: Attachment[]
  sprintOccurrence: { id: number; sprint: { id: number; number: number; name: string } } | null
  createdAt: string
  updatedAt: string
}

/** What the current developer may do with the task now (computed by the API from the task rules). */
export interface TaskActions {
  edit: boolean
  statusTargets: Array<Task['status']>
  assign: boolean
  approve: boolean
  withdrawApproval: boolean
  block: boolean
  unblock: boolean
  changeTeam: boolean
  /**
   * Outcome of App\Domain\Task\TaskDeletionRule (TASK 175): "archive" (the task took part in a
   * sprint, comment mandatory), "delete" (physical deletion), false when refused.
   */
  delete: 'archive' | 'delete' | false
  attachments: boolean
}

/** Response of GET /api/tasks/{id}: the task JSON plus approvals, comments, attachments, blockages and actions. */
export interface TaskDetail extends Task {
  approvals: DeveloperSummary[]
  comments: TaskComment[]
  attachments: Attachment[]
  blockages: TaskBlockage[]
  actions: TaskActions
}

/** Detail of a task (TASK 070). Throws on a non-2xx response (the API message when there is one). */
export async function fetchTaskDetail(taskId: number): Promise<TaskDetail> {
  const response = await apiFetch(`/api/tasks/${taskId}`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    let message = `Task detail load failed with HTTP ${response.status}`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new Error(message)
  }

  return (await response.json()) as TaskDetail
}

/** Body of POST /api/tasks: exactly one of projectId / projectName. */
export interface TaskCreation {
  title: string
  teamId: number
  typeId: number
  projectId?: number
  projectName?: string
  description?: RichTextDocument | null
  dod?: RichTextDocument | null
  storyPoints?: number | null
}

/** Form field a refusal of the creation applies to. */
export type TaskCreationField = 'title' | 'project' | 'team' | 'type' | 'storyPoints'

/** Refusal of the creation: a message per field, or a general message when no field is known. */
export class TaskCreationError extends Error {
  readonly fieldErrors: Partial<Record<TaskCreationField, string>>

  constructor(message: string, fieldErrors: Partial<Record<TaskCreationField, string>> = {}) {
    super(message)
    this.fieldErrors = fieldErrors
  }
}

const VIOLATION_FIELDS: Record<string, TaskCreationField> = {
  title: 'title',
  projectId: 'project',
  projectName: 'project',
  teamId: 'team',
  typeId: 'type',
  storyPoints: 'storyPoints',
}

/**
 * POST /api/tasks; resolves with the created task. Throws a TaskCreationError on a non-2xx
 * response: problem+json violations are mapped by propertyPath, {"error", "field"} by field.
 */
export async function createTask(task: TaskCreation): Promise<Task> {
  const response = await apiFetch('/api/tasks', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(task),
  })

  if (response.ok) {
    return (await response.json()) as Task
  }

  let message = `La création de la tâche a échoué (HTTP ${response.status}).`
  const fieldErrors: Partial<Record<TaskCreationField, string>> = {}
  try {
    const body = (await response.json()) as {
      error?: unknown
      field?: unknown
      violations?: { propertyPath?: string; title?: string }[]
    }
    if (typeof body.error === 'string' && body.error !== '') {
      message = body.error
      if (
        body.field === 'title' ||
        body.field === 'project' ||
        body.field === 'team' ||
        body.field === 'type' ||
        body.field === 'storyPoints'
      ) {
        fieldErrors[body.field] = body.error
      }
    } else if (Array.isArray(body.violations)) {
      for (const violation of body.violations) {
        const field = VIOLATION_FIELDS[violation.propertyPath ?? '']
        if (field !== undefined && violation.title) {
          fieldErrors[field] ??= violation.title
        }
      }
      message = body.violations[0]?.title ?? message
    }
  } catch {
    // Not JSON: keep the generic message.
  }
  throw new TaskCreationError(message, fieldErrors)
}

/** Refusal of the blocking / unblocking API; `code` and `options` come from the 409 body when present. */
export class TaskBlockingError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string | null = null,
    readonly options: string[] = [],
  ) {
    super(message)
  }
}

export type UnblockAssignment = 'self' | 'replace_first'

async function sendBlocking(url: string, body: unknown, fallback: string): Promise<Task> {
  const response = await apiFetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(body),
  })

  if (!response.ok) {
    let message = `${fallback} (HTTP ${response.status})`
    let code: string | null = null
    let options: string[] = []
    try {
      const payload = (await response.json()) as { error?: unknown; code?: unknown; options?: unknown }
      if (typeof payload.error === 'string' && payload.error !== '') {
        message = payload.error
      }
      if (typeof payload.code === 'string') {
        code = payload.code
      }
      if (Array.isArray(payload.options)) {
        options = payload.options.filter((option): option is string => typeof option === 'string')
      }
    } catch {
      // keep the generic message
    }
    throw new TaskBlockingError(message, response.status, code, options)
  }

  return (await response.json()) as Task
}

/** POST /api/tasks/{id}/block with the mandatory comment; resolves with the task JSON. */
export function blockTask(taskId: number, comment: string): Promise<Task> {
  return sendBlocking(`/api/tasks/${taskId}/block`, { comment }, 'Le blocage a échoué')
}

/**
 * POST /api/tasks/{id}/unblock; `assignment` is omitted for a simple unblocking. A 409
 * `assignment_choice_required` throws a TaskBlockingError carrying the offered `options`.
 */
export function unblockTask(taskId: number, assignment?: UnblockAssignment): Promise<Task> {
  return sendBlocking(`/api/tasks/${taskId}/unblock`, assignment === undefined ? {} : { assignment }, 'Le déblocage a échoué')
}

async function callApproval(id: number, method: 'POST' | 'DELETE'): Promise<Task> {
  const response = await apiFetch(`/api/tasks/${id}/approval`, {
    method,
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    let message = `Approval change failed with HTTP ${response.status}`
    try {
      const body = (await response.json()) as { error?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
    } catch {
      // keep the generic message
    }
    throw new Error(message)
  }

  return (await response.json()) as Task
}

/** POST /api/tasks/{id}/approval (TASK 038): the current developer approves the task. */
export function approveTask(id: number): Promise<Task> {
  return callApproval(id, 'POST')
}

/** DELETE /api/tasks/{id}/approval (TASK 038): the current developer withdraws their approval. */
export function withdrawTaskApproval(id: number): Promise<Task> {
  return callApproval(id, 'DELETE')
}
