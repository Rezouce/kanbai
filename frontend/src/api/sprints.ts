import { apiFetch } from './http'

import { filtersToQuery, type TaskFilters } from './taskFilters'
import type { DeveloperSummary, RichTextDocument, Task } from './tasks'

/** A team offered when starting a sprint (GET /api/sprints/team-options). */
export interface SprintTeamOption {
  id: number
  name: string
  /** The current developer belongs to the team. */
  member: boolean
  /** The team already has an active sprint: a new one cannot be started. */
  hasActiveSprint: boolean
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

/** Failure of POST /api/teams/{id}/sprints: carries the HTTP status and the API `code` (e.g. `sprint_selection_changed`, TASK 186). */
export class SprintStartError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string | null = null,
  ) {
    super(message)
  }
}

/**
 * Active teams a sprint can be started for, the developer's teams first (server order).
 * Throws on a non-2xx response.
 */
export async function fetchSprintTeamOptions(): Promise<SprintTeamOption[]> {
  const response = await apiFetch('/api/sprints/team-options', {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint team options load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintTeamOption[]
}

/** Response of POST /api/teams/{id}/sprint-selection: the selected tasks, in backlog order. */
export interface SprintTaskSelection<T = unknown> {
  team: { id: number; name: string; archived: boolean }
  /** Task JSON of GET /api/tasks/{id}: typed by the caller. */
  items: T[]
}

/**
 * Server-side selection of the tasks of a sprint from the task clicked in the backlog.
 * Throws on a non-2xx response (the API message when there is one: 409 active sprint, 422
 * archived team, task not in the backlog or nothing selected).
 */
export async function selectSprintTasks<T = unknown>(teamId: number, boundTaskId: number): Promise<SprintTaskSelection<T>> {
  const response = await apiFetch(`/api/teams/${teamId}/sprint-selection`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ boundTaskId }),
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint task selection failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintTaskSelection<T>
}

/** Response of POST /api/teams/{id}/sprint-preparation. */
/**
 * Capacity check computed by the server (App\Service\Sprint\SprintCapacityCheck, rule
 * App\Domain\Sprint\CapacityDeviation): displayed as is, never recomputed.
 */
export interface SprintCapacityCheck {
  /** Mean capacity of the last closed sprints, null without closed sprint. */
  averageDoneStoryPoints: number | null
  /** abs(planned - average) / average, null without average or with a zero average. */
  deviation: number | null
  /** The deviation in percent, rounded; null without deviation. */
  deviationPercent: number | null
  /** The warning threshold in percent. */
  thresholdPercent: number
  /** The deviation is strictly above the threshold. */
  warning: boolean
}

export interface SprintPreparationItem<T = unknown> {
  /** Task JSON of GET /api/tasks/{id}: typed by the caller. */
  task: T
  estimatedStoryPoints: number | null
  plannedStoryPoints: number | null
  storyPointsRequired: boolean
  violation: 'negative' | 'missing' | 'exceeds_estimate' | null
}

export interface SprintPreparation<T = unknown> {
  team: { id: number; name: string; archived: boolean }
  items: SprintPreparationItem<T>[]
  totalPlannedStoryPoints: number
  valid: boolean
  /** Capacity check of the planned total (TASK 048, computed by the server). */
  capacity: SprintCapacityCheck & {
    /** The confirmCapacityWarning sent. */
    confirmed: boolean
  }
  /** Valid values and the capacity warning, if any, confirmed. */
  canContinue: boolean
}

/**
 * Server-side preparation of the sprint: the selected tasks with their planned story points
 * (prefilled with the estimate unless entered, taskId => value, null = empty) and the checks.
 * Invalid values are not an error (violation per item). Throws on a non-2xx response (the API
 * message when there is one: 409 active sprint, 422 archived team, task not in the backlog or
 * nothing selected). confirmCapacityWarning: the user confirmed the capacity warning.
 */
export async function prepareSprint<T = unknown>(
  teamId: number,
  boundTaskId: number,
  planned: Record<number, number | null> = {},
  confirmCapacityWarning = false,
): Promise<SprintPreparation<T>> {
  const response = await apiFetch(`/api/teams/${teamId}/sprint-preparation`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({
      boundTaskId,
      ...(confirmCapacityWarning ? { confirmCapacityWarning: true } : {}),
      planned: Object.entries(planned)
        .map(([taskId, storyPoints]) => ({ taskId: Number(taskId), storyPoints }))
        .sort((a, b) => a.taskId - b.taskId),
    }),
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint preparation failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintPreparation<T>
}

export interface SprintStartValidationItem<T = unknown> {
  /** Task JSON of GET /api/tasks/{id}: typed by the caller. */
  task: T
  estimatedStoryPoints: number | null
  plannedStoryPoints: number | null
  storyPointsRequired: boolean
  readyForWork: boolean
  /** Estimate or planned value empty. */
  missingStoryPoints: boolean
  violation: 'not_ready_for_work' | 'missing_required_story_points' | null
  plannedViolation: 'negative' | 'missing' | 'exceeds_estimate' | null
}

export interface SprintStartValidation<T = unknown> {
  team: { id: number; name: string; archived: boolean }
  /** Backlog order. */
  items: SprintStartValidationItem<T>[]
  /** Tasks without story points allowed by the rules: a confirmation is required. */
  missingStoryPoints: { warning: boolean; taskIds: number[]; confirmed: boolean }
  /** Tasks in violation missing_required_story_points (TASK 163): excluded from the start, not blocking it. */
  excludedTaskIds: number[]
  /** Tasks in violation not_ready_for_work: they refuse the start, whatever the confirmation. */
  refusedTaskIds: number[]
  /** Capacity check of the planned total (null = 0): informative, never changes canStart. */
  capacity: SprintCapacityCheck & { plannedStoryPoints: number }
  canStart: boolean
}

/**
 * Validations before the sprint start (TASK 049), read again by the server at that moment:
 * planned = the selected tasks with their planned story points (taskId => value, null = empty).
 * Throws on a non-2xx response (the API message when there is one: 409 active sprint, 422
 * archived team, task not in the backlog or no task).
 */
export async function validateSprintStart<T = unknown>(
  teamId: number,
  planned: Record<number, number | null>,
  confirmMissingStoryPoints = false,
): Promise<SprintStartValidation<T>> {
  const response = await apiFetch(`/api/teams/${teamId}/sprint-start-validation`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({
      tasks: Object.entries(planned)
        .map(([taskId, storyPoints]) => ({ taskId: Number(taskId), storyPoints }))
        .sort((a, b) => a.taskId - b.taskId),
      ...(confirmMissingStoryPoints ? { confirmMissingStoryPoints: true } : {}),
    }),
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint start validation failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintStartValidation<T>
}

/** A sprint just started (response of POST /api/teams/{id}/sprints). */
export interface StartedSprint {
  id: number
  number: number
  /** Generated: "Sprint <number> - <team name>", never changed. */
  name: string
  team: { id: number; name: string; archived: boolean }
  startedAt: string
  endedAt: string | null
  /** The tasks of the sprint, backlog order. */
  taskIds: number[]
  /** The selected tasks left out of the start (missing required story points, TASK 163), backlog order. */
  excludedTaskIds: number[]
}

/**
 * Starts the sprint (TASK 050): same body as validateSprintStart, the server runs the
 * validations again. Throws on a non-2xx response (the API message when there is one: 409
 * active sprint, 422 archived team, task not in the backlog, no task or start refused).
 */
export async function startSprint(
  teamId: number,
  planned: Record<number, number | null>,
  confirmMissingStoryPoints = false,
  confirmCapacityWarning = false,
): Promise<StartedSprint> {
  const response = await apiFetch(`/api/teams/${teamId}/sprints`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({
      tasks: Object.entries(planned)
        .map(([taskId, storyPoints]) => ({ taskId: Number(taskId), storyPoints }))
        .sort((a, b) => a.taskId - b.taskId),
      ...(confirmMissingStoryPoints ? { confirmMissingStoryPoints: true } : {}),
      ...(confirmCapacityWarning ? { confirmCapacityWarning: true } : {}),
    }),
  })

  if (!response.ok) {
    let message = `Sprint start failed with HTTP ${response.status}`
    let code: string | null = null
    try {
      const body = (await response.json()) as { error?: unknown; code?: unknown }
      if (typeof body.error === 'string' && body.error !== '') {
        message = body.error
      }
      if (typeof body.code === 'string' && body.code !== '') {
        code = body.code
      }
    } catch {
      // Not JSON: keep the generic message.
    }
    throw new SprintStartError(message, response.status, code)
  }

  return (await response.json()) as StartedSprint
}

/** A task added to the active sprint (response of POST /api/teams/{id}/active-sprint/tasks). */
export interface AddedSprintTask {
  sprintId: number
  taskId: number
  /** Always true: added during the sprint, "Not planned". */
  addedAfterStart: boolean
  expectedStatus: 'not_planned'
  /** Status once in the sprint: To do for a first participation, else unchanged. */
  status: 'todo' | 'in_progress' | 'done'
}

/**
 * Adds a Ready for work task to the active sprint of the team (TASK 051). Throws on a non-2xx
 * response (the API message when there is one: 409 no active sprint, 422 task not in the
 * backlog, already in the sprint, blocked, not Ready for work or missing required story points).
 */
export async function addTaskToActiveSprint(teamId: number, taskId: number): Promise<AddedSprintTask> {
  const response = await apiFetch(`/api/teams/${teamId}/active-sprint/tasks`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ taskId }),
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint task addition failed with HTTP ${response.status}`))
  }

  return (await response.json()) as AddedSprintTask
}

/** A closed sprint of the capacity history (GET /api/teams/{id}/sprint-capacity-history). */
export interface SprintCapacity {
  id: number
  number: number
  name: string
  startedAt: string
  endedAt: string
  /** Capacity: done story points of the tasks planned at start. */
  doneStoryPoints: number
  /** Done story points of the tasks added during the sprint, never part of the capacity. */
  notPlannedStoryPoints: number
}

export interface SprintCapacityHistory {
  team: { id: number; name: string; archived: boolean }
  /** The four last closed sprints at most, most recently closed first; empty without closed sprint. */
  sprints: SprintCapacity[]
  /** Mean capacity of the sprints, null without closed sprint. */
  averageDoneStoryPoints: number | null
}

/**
 * Capacity history of the team. Throws on a non-2xx response (the API message when there is one).
 */
export async function fetchSprintCapacityHistory(teamId: number): Promise<SprintCapacityHistory> {
  const response = await apiFetch(`/api/teams/${teamId}/sprint-capacity-history`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint capacity history load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintCapacityHistory
}

/** The values entered for a task at the sprint closing (null = empty). */
export interface SprintClosingEntry {
  taskId: number
  doneStoryPoints: number | null
  remainingStoryPoints: number | null
  /** Plain text; required when the story points are modified (TASK 053). */
  comment?: string | null
}

export interface SprintClosingItem<T = unknown> {
  /** Task JSON of GET /api/tasks/{id}: typed by the caller. */
  task: T
  /** Snapshot of the occurrence, not the current estimate of the task. */
  plannedStoryPoints: number | null
  initialTotalStoryPoints: number | null
  addedAfterStart: boolean
}

/** Response of GET /api/teams/{id}/active-sprint/closing. */
export interface SprintClosing<T = unknown> {
  team: { id: number; name: string; archived: boolean }
  sprint: { id: number; number: number; name: string }
  /** The tasks of the active sprint, in the order they entered it. */
  items: SprintClosingItem<T>[]
}

/**
 * Tasks of the active sprint of a team, for its closing (TASK 052). Throws on a non-2xx
 * response (the API message when there is one: 404 unknown team, 409 no active sprint).
 */
export async function fetchSprintClosing<T = unknown>(teamId: number): Promise<SprintClosing<T>> {
  const response = await apiFetch(`/api/teams/${teamId}/active-sprint/closing`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint closing load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintClosing<T>
}

export interface SprintClosingValidationItem<T = unknown> extends SprintClosingItem<T> {
  doneStoryPoints: number | null
  remainingStoryPoints: number | null
  revisedTotalStoryPoints: number | null
  /** The revised total differs from the initial total. */
  storyPointsModified: boolean
  /** Trimmed, null when blank. */
  comment: string | null
  violations: string[]
}

/** Response of POST /api/teams/{id}/active-sprint/closing-validation. */
export interface SprintClosingValidation<T = unknown> {
  items: SprintClosingValidationItem<T>[]
  canClose: boolean
}

/**
 * Server-side check of the values entered for the tasks of the active sprint (read only);
 * invalid entries are still a 2xx ("canClose": false). Throws on a non-2xx response (the API
 * message when there is one: 404 unknown team, 409 no active sprint, 422 task not in the sprint).
 */
export async function validateSprintClosing<T = unknown>(
  teamId: number,
  entries: SprintClosingEntry[],
): Promise<SprintClosingValidation<T>> {
  const response = await apiFetch(`/api/teams/${teamId}/active-sprint/closing-validation`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ tasks: entries }),
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint closing validation failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintClosingValidation<T>
}

/** A sprint just closed (response of POST /api/teams/{id}/active-sprint/closing). */
export type ClosedSprint = Omit<StartedSprint, 'excludedTaskIds'>

/**
 * Closes the active sprint for good (TASK 054, second click on "Terminer sprint"): same body as
 * validateSprintClosing, the server validates again. Throws on a non-2xx response (the API message
 * when there is one: 404 unknown team, 409 no active sprint, 422 task not in the sprint or closing
 * refused).
 */
export async function closeSprint(teamId: number, entries: SprintClosingEntry[]): Promise<ClosedSprint> {
  const response = await apiFetch(`/api/teams/${teamId}/active-sprint/closing`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ tasks: entries, confirmed: true }),
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint closing failed with HTTP ${response.status}`))
  }

  return (await response.json()) as ClosedSprint
}

/** Response of GET /api/sprints/{id}/closing-comments (comments are the task comment JSON). */
export interface SprintClosingComments<C = unknown> {
  sprint: { id: number; number: number; name: string }
  items: { taskId: number; comment: C }[]
}

/**
 * Story points modification comments of a sprint, in the order of its tasks (TASK 053). Throws
 * on a non-2xx response (the API message when there is one: 404 unknown sprint).
 */
export async function fetchSprintClosingComments<C = unknown>(sprintId: number): Promise<SprintClosingComments<C>> {
  const response = await apiFetch(`/api/sprints/${sprintId}/closing-comments`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Sprint closing comments load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as SprintClosingComments<C>
}

/** A closed sprint of the list of GET /api/teams/{id}/closed-sprints (dates RFC 3339, UTC). */
export interface ClosedSprintSummary {
  id: number
  number: number
  name: string
  startedAt: string
  endedAt: string
}

/** Response of GET /api/teams/{id}/closed-sprints, most recently closed first. */
export interface ClosedSprintList {
  team: { id: number; name: string; archived: boolean }
  sprints: ClosedSprintSummary[]
}

/** Archive data of an archived task of a closed sprint. */
export interface ClosedSprintArchive {
  archivedAt: string | null
  archivedBy: DeveloperSummary | null
  comment: string | null
}

/** Data of the participation of a task in a closed sprint (never the current task). */
export interface ClosedSprintOccurrence {
  id: number
  addedAfterStart: boolean
  addedAt: string
  statusAtStart: string | null
  statusAtEnd: string | null
  plannedStoryPoints: number | null
  initialTotalStoryPoints: number | null
  expectedStatus: string
  typeAtEntry: { id: number; name: string }
  doneStoryPoints: number | null
  revisedRemainingStoryPoints: number | null
  revisedTotalStoryPoints: number | null
}

/** A task of a closed sprint; closingComment is the task comment JSON (TipTap content). */
export interface ClosedSprintItem {
  task: Task
  archive: ClosedSprintArchive | null
  occurrence: ClosedSprintOccurrence
  closingComment: {
    id: number
    content: RichTextDocument | null
    author: DeveloperSummary
    createdAt: string
    [key: string]: unknown
  } | null
}

/** Response of GET /api/sprints/{id}: a closed sprint with its tasks. */
export interface ClosedSprintDetail {
  id: number
  number: number
  name: string
  team: { id: number; name: string; archived: boolean }
  startedAt: string
  endedAt: string
  types?: Array<{ id: number; name: string }>
  items: ClosedSprintItem[]
}

/**
 * Closed sprints of a team, most recently closed first (TASK 055). Throws on a non-2xx response
 * (the API message when there is one: 404 unknown team).
 */
export async function fetchClosedSprints(teamId: number): Promise<ClosedSprintList> {
  const response = await apiFetch(`/api/teams/${teamId}/closed-sprints`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Closed sprints load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as ClosedSprintList
}

/**
 * A closed sprint with its tasks (TASK 055), optionally restricted by the task filters (TASK 057,
 * repeated query parameters; none when no filter has a value). Throws on a non-2xx response (the API message when
 * there is one: 404 unknown sprint, 409 sprint still active).
 */
export async function fetchClosedSprint(sprintId: number, filters?: Partial<TaskFilters>): Promise<ClosedSprintDetail> {
  const query = filters === undefined ? '' : filtersToQuery(filters).toString()
  const response = await apiFetch(query === '' ? `/api/sprints/${sprintId}` : `/api/sprints/${sprintId}?${query}`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Closed sprint load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as ClosedSprintDetail
}

/** A comment relevant to a participation of the meeting view (TASK 058). */
export interface MeetingReportComment {
  kind: 'blockage' | 'closing' | 'archive'
  text: string
  author: DeveloperSummary | null
  at: string | null
}

/** `done`, `revisedRemaining` and `revisedTotal` are null for an active sprint. */
export interface MeetingReportStoryPoints {
  planned: number | null
  initialTotal: number | null
  done: number | null
  revisedRemaining: number | null
  revisedTotal: number | null
}

/** One participation of the meeting view (the DoD is never included). */
export interface MeetingReportRow {
  id: number
  project: { id: number; name: string }
  title: string
  type: { id: number; name: string }
  assignees: DeveloperSummary[]
  addedAfterStart: boolean
  /** `not_planned` for a task added during the sprint. */
  statusAtStart: 'todo' | 'in_progress' | 'done' | 'not_planned' | null
  statusAtEnd: 'todo' | 'in_progress' | 'done' | null
  expectedStatus: 'in_progress' | 'done' | 'not_planned'
  storyPoints: MeetingReportStoryPoints
  comments: MeetingReportComment[]
}

/** Response of GET /api/sprints/{id}/meeting-report. */
export interface MeetingReport {
  sprint: {
    id: number
    number: number
    name: string
    team: { id: number; name: string; archived: boolean }
    startedAt: string
    /** null while the sprint is active. */
    endedAt: string | null
  }
  rows: MeetingReportRow[]
}

/**
 * Data of the HTML meeting view of a sprint, closed or active (TASK 058, TASK 156), optionally
 * restricted by the task filters (repeated query parameters; none when no filter has a value).
 * Throws on a non-2xx response (the API message when there is one: 404 unknown sprint).
 */
export async function fetchMeetingReport(sprintId: number, filters?: Partial<TaskFilters>): Promise<MeetingReport> {
  const query = filters === undefined ? '' : filtersToQuery(filters).toString()
  const response = await apiFetch(query === '' ? `/api/sprints/${sprintId}/meeting-report` : `/api/sprints/${sprintId}/meeting-report?${query}`, {
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new Error(await failureMessage(response, `Meeting report load failed with HTTP ${response.status}`))
  }

  return (await response.json()) as MeetingReport
}
